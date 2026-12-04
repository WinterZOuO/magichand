<?php

namespace MagicBusiness\Services;

/**
 * Authorisation of DIRECT media requests (view/xsendfile.php, view/hls.php): the file the browser asks for is not
 * a "video page", so the playback hook cannot see which video it belongs to. Every identifier in the request
 * (file, folder, videoDirectory, and the directory in the original /videos/<dir>/ URL) is reduced to candidate
 * AVideo filenames; EVERY candidate that maps to a video must be authorised, and at least one must map.
 * That closes the Phase 0 flaw where a free "folder" could unlock a paid "file" (first match won).
 */
final class MediaGuard
{
    /** Trailing tokens AVideo appends to a video's filename for renditions (video_x_720.mp4, video_x_SD.mp4, ...). */
    private const RENDITION_SUFFIX = '/_(\d{3,4}|Low|SD|HD|FullHD|2K|4K|8K|UHD)$/i';
    private const MEDIA_EXTENSION = '/\.(mp4|webm|m3u8|mp3|ogg|ts|m4s|jpg|jpeg|png|gif|webp|vtt|srt)$/i';

    /** @var AvideoGateway */
    private $gateway;
    /** @var EntitlementService */
    private $entitlements;
    /** @var string[] addresses that identify AVideo's own components (Encoder shares the container network) */
    private $internalAddresses;

    /** @param string[] $internalAddresses */
    public function __construct(AvideoGateway $gateway, EntitlementService $entitlements, array $internalAddresses = ['127.0.0.1', '::1'])
    {
        $this->gateway = $gateway;
        $this->entitlements = $entitlements;
        $this->internalAddresses = $internalAddresses;
    }

    /**
     * Candidate AVideo filenames named by a media request.
     * @param array<string,mixed> $query $_GET of the request
     * @return string[]
     */
    public static function candidates(array $query, string $requestUri = ''): array
    {
        $raw = [];
        foreach (['file', 'folder', 'videoDirectory'] as $key) {
            if (isset($query[$key]) && is_string($query[$key])) {
                $raw[] = $query[$key];
            }
        }
        $path = (string) parse_url($requestUri, PHP_URL_PATH);
        if ($path !== '' && preg_match('#/videos/([^/]+)#', rawurldecode($path), $m)) {
            $raw[] = $m[1];
        }
        $out = [];
        foreach ($raw as $value) {
            $value = str_replace('\\', '/', $value);
            if (strpos($value, "\0") !== false) {
                continue;
            }
            // "<dir>/res720/index.m3u8" and "<dir>/" -> first segment; a bare file name stays as is. For "file" core uses basename().
            $segments = array_values(array_filter(explode('/', trim($value, '/')), static function ($s) {
                return $s !== '';
            }));
            foreach ([$segments[0] ?? '', end($segments) ?: ''] as $segment) {
                foreach (self::expand($segment) as $name) {
                    $out[$name] = true;
                }
            }
        }
        return array_keys($out);
    }

    /** "video_x_720.mp4" -> ["video_x_720", "video_x"] (stem and the stems with trailing "_token" parts removed, max 2). */
    private static function expand(string $segment): array
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{3,255}$/', $segment) || preg_match('/^\.+$/', $segment) || stripos($segment, 'index') === 0) {
            return [];
        }
        $stem = (string) preg_replace(self::MEDIA_EXTENSION, '', $segment);
        $names = [];
        for ($i = 0; $i < 3 && strlen($stem) >= 3; $i++) {
            $names[] = $stem;
            $next = (string) preg_replace(self::RENDITION_SUFFIX, '', $stem);
            if ($next === $stem) {
                // also try dropping one arbitrary trailing "_token" (random id part) once
                $pos = strrpos($stem, '_');
                $next = $pos === false ? $stem : substr($stem, 0, $pos);
                if ($next === $stem || $i > 0) {
                    break;
                }
            }
            $stem = $next;
        }
        return $names;
    }

    public function isInternal(?string $remoteAddr): bool
    {
        return $remoteAddr !== null && in_array($remoteAddr, $this->internalAddresses, true);
    }

    /**
     * @param array<string,mixed> $query
     * @return array{allowed:bool,reason:string,videoIds:int[]}
     */
    public function authorize(int $usersId, array $query, string $requestUri, ?string $remoteAddr): array
    {
        if ($this->isInternal($remoteAddr)) {
            return ['allowed' => true, 'reason' => 'INTERNAL', 'videoIds' => []];
        }
        try {
            $ids = [];
            foreach (self::candidates($query, $requestUri) as $name) {
                $video = $this->gateway->videoByFilename($name);
                if ($video !== null) {
                    $ids[$video['id']] = true;
                }
            }
            if (!$ids) {
                return ['allowed' => false, 'reason' => Decision::NO_PRODUCT, 'videoIds' => []];
            }
            foreach (array_keys($ids) as $videoId) {
                $d = $this->entitlements->decide($usersId, (int) $videoId);
                if (!$d->allowed) {
                    return ['allowed' => false, 'reason' => $d->reason, 'videoIds' => array_keys($ids)];
                }
            }
            return ['allowed' => true, 'reason' => 'AUTHORIZED', 'videoIds' => array_keys($ids)];
        } catch (\Throwable $e) {
            Logger::error('media guard failed, denying', ['exception' => get_class($e), 'message' => $e->getMessage()]);
            return ['allowed' => false, 'reason' => Decision::ERROR, 'videoIds' => []];
        }
    }
}
