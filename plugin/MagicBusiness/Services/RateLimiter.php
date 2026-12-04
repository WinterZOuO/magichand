<?php

namespace MagicBusiness\Services;

/**
 * Fixed-window rate limiter stored in mh_rate_limits (shared by all PHP workers). Call it OUTSIDE business
 * transactions so a rejected request still counts. Buckets: "<action>:<user id or ip>".
 */
final class RateLimiter
{
    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;

    public function __construct(Db $db, Clock $clock)
    {
        $this->db = $db;
        $this->clock = $clock;
    }

    /**
     * Count one attempt; throws ServiceException::rateLimited when more than $limit attempts happened in the window.
     */
    public function hit(string $bucket, int $limit, int $windowSeconds): void
    {
        $now = $this->clock->now()->getTimestamp();
        $start = intdiv($now, $windowSeconds) * $windowSeconds;
        $bucket = substr($bucket, 0, 100);
        $this->db->exec(
            'INSERT INTO mh_rate_limits (bucket, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1',
            [$bucket, $start]
        );
        $hits = (int) $this->db->value('SELECT hits FROM mh_rate_limits WHERE bucket = ? AND window_start = ?', [$bucket, $start]);
        if ($hits > $limit) {
            throw ServiceException::rateLimited($start + $windowSeconds - $now);
        }
    }

    /** Remove windows older than $olderThanSeconds (called by the minute job). */
    public function purge(int $olderThanSeconds = 86400): int
    {
        return $this->db->exec('DELETE FROM mh_rate_limits WHERE window_start < ?', [$this->clock->now()->getTimestamp() - $olderThanSeconds]);
    }
}
