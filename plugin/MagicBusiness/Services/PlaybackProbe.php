<?php

namespace MagicBusiness\Services;

/**
 * PHASE 0 EXPERIMENT - verifies which AVideo playback paths a plugin can really control.
 *
 * Inert by default (mode "off": every method returns "no opinion" / does nothing).
 * Phase 1 replaces this with the Entitlement Service; the findings are recorded in
 * docs/architecture/AVIDEO-INTEGRATION.md ("Playback authorization").
 *
 *   mode off    no opinion.
 *   mode deny   userCanWatchVideo() = -1 for the listed videos (admins unaffected, core checks
 *               User::isAdmin() first); xsendfilePreVideoPlay() answers 403 for the listed videos.
 *   mode grant  userCanWatchVideo() = +1 for the listed videos ONLY for the listed users, -1 for
 *               every other user (so a video marked only_for_paid becomes visible to them alone);
 *               xsendfilePreVideoPlay() answers 403 unless the current user is in the list.
 */
final class PlaybackProbe
{
    public const MODE_OFF = 'off';
    public const MODE_DENY = 'deny';
    public const MODE_GRANT = 'grant';

    /**
     * Decision for AVideo's PluginAbstract::userCanWatchVideo(): 0 = no opinion, 1 = allow, -1 = deny.
     * @param array{mode?:string,videoIds?:string,userIds?:string} $config
     */
    public static function decideWatch(int $usersId, int $videosId, array $config): int
    {
        $mode = $config['mode'] ?? self::MODE_OFF;
        if ($mode === self::MODE_OFF || $videosId <= 0) {
            return 0;
        }
        if (!in_array($videosId, self::ids($config['videoIds'] ?? ''), true)) {
            return 0;
        }
        if ($mode === self::MODE_DENY) {
            return -1;
        }
        if ($mode === self::MODE_GRANT) {
            return ($usersId > 0 && in_array($usersId, self::ids($config['userIds'] ?? ''), true)) ? 1 : -1;
        }
        return 0;
    }

    /**
     * Direct-media guard, run from xsendfilePreVideoPlay() (view/xsendfile.php, view/hls.php).
     * Terminates the request with 403 when the probe says "no" for the requested file.
     */
    public static function guardDirectMedia(array $config): void
    {
        $mode = $config['mode'] ?? self::MODE_OFF;
        if ($mode === self::MODE_OFF) {
            return;
        }
        $videosId = self::requestedVideoId();
        if ($videosId <= 0) {
            return;
        }
        $usersId = class_exists('User') ? (int) \User::getId() : 0;
        if ($usersId > 0 && class_exists('User') && \User::isAdmin($usersId)) {
            return;
        }
        if (self::decideWatch($usersId, $videosId, $config) < 0) {
            Logger::info('direct media denied by probe', ['videos_id' => $videosId, 'users_id' => $usersId]);
            http_response_code(403);
            header('Content-Type: text/plain');
            echo 'Forbidden by MagicBusiness playback probe';
            exit;
        }
    }

    /**
     * Map the current direct-media request to videos.id. view/xsendfile.php passes ?file=<name>&folder=<dir/>,
     * view/hls.php passes ?videoDirectory=<dir>[/<resolution>].
     */
    public static function requestedVideoId(): int
    {
        if (!class_exists('Video')) {
            return 0;
        }
        $candidates = [];
        if (!empty($_GET['videoDirectory'])) {
            $candidates[] = (string) $_GET['videoDirectory'];
        }
        if (!empty($_GET['folder'])) {
            $candidates[] = rtrim((string) $_GET['folder'], '/');
        }
        if (!empty($_GET['file'])) {
            $candidates[] = (string) $_GET['file'];
        }
        foreach ($candidates as $candidate) {
            $name = self::videoFilenameFrom($candidate);
            if ($name === '') {
                continue;
            }
            $row = \Video::getVideoFromFileName($name, true);
            if (!empty($row['id'])) {
                return (int) $row['id'];
            }
        }
        return 0;
    }

    /** "abc_123/res720" -> "abc_123"; "abc_123_720.mp4" -> "abc_123"; "index.mp4" -> "". */
    public static function videoFilenameFrom(string $candidate): string
    {
        $candidate = str_replace('\\', '/', $candidate);
        $candidate = explode('/', trim($candidate, '/'))[0] ?? '';
        $candidate = preg_replace('/\.(mp4|webm|m3u8|mp3|ogg|ts|jpg|gif|webp)$/i', '', $candidate);
        $candidate = preg_replace('/_(\d{3,4})$/', '', (string) $candidate);
        if (!preg_match('/^[A-Za-z0-9_.-]{3,255}$/', (string) $candidate)
            || preg_match('/^\.+$/', (string) $candidate)
            || preg_match('/^index/i', (string) $candidate)) {
            return '';
        }
        return (string) $candidate;
    }

    /** @return int[] */
    public static function ids(string $csv): array
    {
        $ids = [];
        foreach (explode(',', $csv) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part) && (int) $part > 0) {
                $ids[] = (int) $part;
            }
        }
        return array_values(array_unique($ids));
    }
}
