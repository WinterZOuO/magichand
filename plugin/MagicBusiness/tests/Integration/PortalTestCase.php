<?php

use MagicBusiness\Controllers\Portal\AdminPortal;
use MagicBusiness\Controllers\Portal\MemberPortal;
use MagicBusiness\Controllers\Portal\Portal;
use MagicBusiness\Controllers\Portal\Request;
use MagicBusiness\Controllers\Portal\Response;
use MagicBusiness\Controllers\Portal\TutorPortal;
use MagicBusiness\Services\Csrf;

/**
 * Base of the portal tests. A portal is driven exactly as the front controller does it: a Request built from plain values
 * (session user id, session id, Origin, CSRF token) goes into Portal::handle(), and the JSON form of the answer is checked.
 * Users: $this->root (AVideo administrator), $this->tutor (approved tutor with a published video), $this->buyer (member).
 */
abstract class PortalTestCase extends CommerceTestCase
{
    protected const BASE = 'https://magichand.test/';
    protected const SECRET = 'portal-test-secret-0123456789abcdef0123';

    /** @var string[] "user:video" pairs the portals asked to drop from AVideo's cached playback verdict */
    protected $purged = [];

    protected function portal(string $name): Portal
    {
        $classes = ['member' => MemberPortal::class, 'tutor' => TutorPortal::class, 'admin' => AdminPortal::class];
        $class = $classes[$name];
        return new $class($this->c, self::SECRET, self::BASE, function (int $usersId, int $videosId): void {
            $this->purged[] = $usersId . ':' . $videosId;
        }, self::BASE . 'user');
    }

    protected function csrf(int $usersId): string
    {
        return Csrf::issue($usersId, 'session-' . $usersId, self::SECRET);
    }

    /**
     * Like PHP's $_GET/$_POST, every submitted scalar reaches the portal as a string, except the one rewrite that AVideo's
     * objects/security.php applies to every request on the live site: a parameter whose name ends in "_id" becomes an
     * integer (0 when empty or not a number). A test that skipped that would pass here and fail behind AVideo.
     * @param array<string,mixed> $query @param array<string,mixed> $post
     */
    protected function request(string $method, array $query, array $post, int $usersId, bool $json = true, ?string $origin = 'https://magichand.test'): Request
    {
        $asAvideoDeliversIt = static function (array $in): array {
            $out = [];
            foreach ($in as $key => $v) {
                if (preg_match('/_id$/i', (string) $key) === 1 && (is_scalar($v) || $v === null)) {
                    $out[$key] = intval($v);
                } else {
                    $out[$key] = is_scalar($v) ? (string) $v : $v;
                }
            }
            return $out;
        };
        return new Request($method, $asAvideoDeliversIt($query), $asAvideoDeliversIt($post), $usersId, 'session-' . $usersId, '203.0.113.9', $origin, $json);
    }

    /** @param array<string,mixed> $query */
    protected function get(string $portal, string $page, int $usersId, array $query = [], bool $json = true): Response
    {
        return $this->portal($portal)->handle($this->request('GET', [Request::PAGE_PARAM => $page] + $query, [], $usersId, $json));
    }

    /**
     * POST an action. $opts: csrf (string|null = omit), origin (string|null = omit), json (bool).
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $opts
     */
    protected function post(string $portal, string $action, int $usersId, array $fields = [], array $opts = []): Response
    {
        $csrf = array_key_exists('csrf', $opts) ? $opts['csrf'] : $this->csrf($usersId);
        $post = ['action' => $action] + $fields;
        if ($csrf !== null) {
            $post['csrf'] = $csrf;
        }
        $origin = array_key_exists('origin', $opts) ? $opts['origin'] : 'https://magichand.test';
        return $this->portal($portal)->handle($this->request('POST', [Request::PAGE_PARAM => 'dashboard'], $post, $usersId, $opts['json'] ?? true, $origin));
    }

    /** The "data" of a successful JSON answer. @return array<string,mixed> */
    protected function data(Response $r): array
    {
        $this->assertSame(Response::JSON, $r->kind, 'expected a JSON answer');
        $this->assertSame(200, $r->status, json_encode($r->payload));
        $this->assertFalse($r->payload['error'], json_encode($r->payload));
        return $r->payload['data'];
    }

    protected function assertRefused(Response $r, int $status, string $code, string $note = ''): void
    {
        $this->assertSame($status, $r->status, $note . ' ' . json_encode($r->payload));
        $this->assertTrue($r->payload['error'] ?? false, $note . ' ' . json_encode($r->payload));
        $this->assertSame($code, $r->payload['code'], $note);
    }

    /** One block of a JSON page by id. @param array<string,mixed> $data @return array<string,mixed> */
    protected function block(array $data, string $id): array
    {
        foreach ($data['blocks'] as $b) {
            if (($b['id'] ?? null) === $id) {
                return $b;
            }
        }
        $this->fail('no block "' . $id . '" on page ' . $data['page'] . ' (has: ' . implode(', ', array_map(static function ($b) {
            return (string) ($b['id'] ?? $b['type']);
        }, $data['blocks'])) . ')');
    }

    /** Rows of a table block, cells reduced to text (links to their text, money to the display string). @param array<string,mixed> $data @return array<int,array<string,mixed>> */
    protected function rowsOf(array $data, string $blockId): array
    {
        $out = [];
        foreach ($this->block($data, $blockId)['rows'] as $row) {
            $flat = [];
            foreach ($row as $k => $cell) {
                $flat[$k] = is_array($cell) ? ($cell['display'] ?? $cell['text'] ?? $cell['button'] ?? json_encode($cell)) : $cell;
            }
            $out[] = $flat;
        }
        return $out;
    }

    /** Facts of a JSON page. @return array<string,mixed> */
    protected function facts(Response $r): array
    {
        return (array) $this->data($r)['facts'];
    }

    /** Buy the default video as $buyer through the member portal and pay with the simulator. @return string order number */
    protected function buyThroughPortal(int $buyer, ?int $videoId = null): string
    {
        $d = $this->data($this->post('member', 'buy_video', $buyer, ['videos_id' => $videoId ?? $this->video, 'provider' => 'simulator']));
        $orderNo = (string) $d['order_no'];
        $this->assertStringContainsString('section=simulator', $d['redirect_url']);
        $this->data($this->post('member', 'simulate', $buyer, ['order_no' => $orderNo, 'outcome' => 'success']));
        return $orderNo;
    }
}
