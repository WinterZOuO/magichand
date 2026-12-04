<?php

namespace MagicBusiness\Services;

/**
 * Gateway implementation that reads the AVideo tables with SQL (verified columns of v29.10.0:
 * users.id/user/name/email/isAdmin/status/created, videos.id/users_id/title/filename/status/type/created).
 * Using SQL instead of AVideo's static classes keeps hooks free of session state and makes the code testable.
 */
final class SqlAvideoGateway implements AvideoGateway
{
    /** @var Db */
    private $db;
    /** @var string */
    private $videosDir;
    /** @var callable|null fn(array $video): bool */
    private $mp4Checker;

    public function __construct(Db $db, string $videosDir, ?callable $mp4Checker = null)
    {
        $this->db = $db;
        $this->videosDir = rtrim($videosDir, '/\\');
        $this->mp4Checker = $mp4Checker;
    }

    public function user(int $usersId): ?array
    {
        if ($usersId <= 0) {
            return null;
        }
        $r = $this->db->row('SELECT id, user, name, email, status, isAdmin FROM users WHERE id = ?', [$usersId]);
        if ($r === null) {
            return null;
        }
        return [
            'id' => (int) $r['id'], 'user' => (string) $r['user'], 'name' => (string) ($r['name'] ?? ''),
            'email' => (string) ($r['email'] ?? ''), 'status' => (string) $r['status'], 'isAdmin' => (int) $r['isAdmin'] === 1,
        ];
    }

    public function isCoreAdmin(int $usersId): bool
    {
        if ($usersId <= 0) {
            return false;
        }
        return (int) $this->db->value('SELECT isAdmin FROM users WHERE id = ? AND status = ?', [$usersId, 'a']) === 1;
    }

    public function countUsers(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM users');
    }

    public function displayName(int $usersId): string
    {
        $u = $this->user($usersId);
        if ($u === null) {
            return 'user #' . $usersId;
        }
        return $u['name'] !== '' ? $u['name'] : ($u['user'] !== '' ? $u['user'] : 'user #' . $usersId);
    }

    public function searchUsers(string $query, int $limit = 50, int $offset = 0): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $query = trim($query);
        if ($query === '') {
            return $this->db->all('SELECT id, user, name, email, created, isAdmin FROM users ORDER BY id DESC LIMIT ? OFFSET ?', [$limit, $offset]);
        }
        if (ctype_digit($query)) {
            return $this->db->all('SELECT id, user, name, email, created, isAdmin FROM users WHERE id = ? ORDER BY id DESC LIMIT ? OFFSET ?', [(int) $query, $limit, $offset]);
        }
        $like = '%' . addcslashes($query, '%_\\') . '%';
        return $this->db->all(
            'SELECT id, user, name, email, created, isAdmin FROM users WHERE user LIKE ? OR name LIKE ? OR email LIKE ? ORDER BY id DESC LIMIT ? OFFSET ?',
            [$like, $like, $like, $limit, $offset]
        );
    }

    public function video(int $videosId): ?array
    {
        if ($videosId <= 0) {
            return null;
        }
        return $this->normalizeVideo($this->db->row('SELECT id, users_id, title, filename, status, type, created FROM videos WHERE id = ?', [$videosId]));
    }

    public function videoByFilename(string $filename): ?array
    {
        if ($filename === '') {
            return null;
        }
        return $this->normalizeVideo($this->db->row('SELECT id, users_id, title, filename, status, type, created FROM videos WHERE filename = ? LIMIT 1', [$filename]));
    }

    public function videosOwnedBy(int $usersId, int $limit = 200, int $offset = 0): array
    {
        $rows = $this->db->all(
            'SELECT id, users_id, title, filename, status, type, created FROM videos WHERE users_id = ? ORDER BY id DESC LIMIT ? OFFSET ?',
            [$usersId, max(1, min(500, $limit)), max(0, $offset)]
        );
        return array_map([$this, 'normalizeVideo'], $rows);
    }

    public function videosByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function ($i) {
            return $i > 0;
        })));
        if (!$ids) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach ($this->db->all("SELECT id, users_id, title, filename, status, type, created FROM videos WHERE id IN ($marks)", $ids) as $r) {
            $v = $this->normalizeVideo($r);
            $out[$v['id']] = $v;
        }
        return $out;
    }

    public function hasProgressiveMp4(array $video): bool
    {
        if ($this->mp4Checker !== null) {
            return (bool) ($this->mp4Checker)($video);
        }
        $name = (string) ($video['filename'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_.-]{3,255}$/', $name) || strpos($name, '..') !== false) {
            return false;
        }
        $files = glob($this->videosDir . '/' . $name . '/*.mp4');
        return is_array($files) && count($files) > 0;
    }

    private function normalizeVideo(?array $r): ?array
    {
        if ($r === null) {
            return null;
        }
        return [
            'id' => (int) $r['id'], 'users_id' => (int) $r['users_id'], 'title' => (string) $r['title'],
            'filename' => (string) $r['filename'], 'status' => (string) $r['status'], 'type' => (string) $r['type'],
            'created' => (string) $r['created'],
        ];
    }
}
