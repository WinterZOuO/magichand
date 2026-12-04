<?php

namespace MagicBusiness\Services;

/**
 * Scheduled housekeeping, one pass per minute (AVideo's Scheduler calls MagicBusiness::executeEveryMinute(); the same
 * pass can be run by `php install/job.php minute`). Every step is independent and idempotent, so an overlapping or
 * repeated run is harmless, and a failing step never blocks the others.
 *
 *   maturity  pending earnings whose hold period ended become available (ledger, idempotent per commission)
 *   expiry    unpaid orders older than the configured lifetime are cancelled
 *   purge     expired rate-limit windows are deleted (every tenth minute)
 */
final class Maintenance
{
    public const META_LAST_RUN = 'maintenance.last_run_utc';

    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var MaturityService */
    private $maturity;
    /** @var OrderService */
    private $orders;
    /** @var RateLimiter */
    private $limiter;

    public function __construct(Db $db, Clock $clock, MaturityService $maturity, OrderService $orders, RateLimiter $limiter)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->maturity = $maturity;
        $this->orders = $orders;
        $this->limiter = $limiter;
    }

    /**
     * @return array{matured:int,expired:int,purged:int,errors:string[],ran_at:string}
     */
    public function minute(): array
    {
        $now = $this->clock->now();
        $result = ['matured' => 0, 'expired' => 0, 'purged' => 0, 'errors' => [], 'ran_at' => $now->format('Y-m-d\TH:i:s\Z')];
        $steps = [
            'maturity' => function () use ($now) {
                return $this->maturity->matureDue($now);
            },
            'expiry' => function () use ($now) {
                return $this->orders->expirePending($now);
            },
        ];
        if (intdiv($now->getTimestamp(), 60) % 10 === 0) {
            $steps['purge'] = function () {
                return $this->limiter->purge();
            };
        }
        foreach ($steps as $name => $step) {
            try {
                $key = ['maturity' => 'matured', 'expiry' => 'expired', 'purge' => 'purged'][$name];
                $result[$key] = (int) $step();
            } catch (\Throwable $e) {
                $result['errors'][] = $name;
                Logger::error('maintenance step failed', ['step' => $name, 'exception' => get_class($e), 'message' => $e->getMessage()]);
            }
        }
        try {
            $this->db->exec(
                'INSERT INTO mh_plugin_meta (meta_key, meta_value, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value), updated_at = VALUES(updated_at)',
                [self::META_LAST_RUN, $result['ran_at'], SystemClock::sql($now)]
            );
        } catch (\Throwable $e) {
            Logger::error('maintenance heartbeat failed', ['exception' => get_class($e), 'message' => $e->getMessage()]);
            $result['errors'][] = 'heartbeat';
        }
        return $result;
    }

    /** When the minute job last ran (UTC ISO-8601), or null if it never did. */
    public function lastRun(): ?string
    {
        $v = $this->db->value('SELECT meta_value FROM mh_plugin_meta WHERE meta_key = ?', [self::META_LAST_RUN]);
        return $v === null ? null : (string) $v;
    }
}
