<?php

namespace MagicBusiness\Services;

/**
 * Scheduled housekeeping of the money side: when the hold period of a sale ends, the tutor's share moves from
 * "pending" to "available" (ledger transaction mature:<commission id>, idempotent). Run every minute by the plugin's
 * executeEveryMinute() hook, by `php install/job.php maturity`, and directly by tests with a controlled clock.
 */
final class MaturityService
{
    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var Ledger */
    private $ledger;
    /** @var AuditLog */
    private $audit;

    public function __construct(Db $db, Clock $clock, Ledger $ledger, AuditLog $audit)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->ledger = $ledger;
        $this->audit = $audit;
    }

    /**
     * Mature every PENDING commission whose hold period has ended.
     * @return int number of commissions matured
     */
    public function matureDue(?\DateTimeImmutable $now = null, int $limit = 500): int
    {
        $now = $now ?? $this->clock->now();
        $nowSql = SystemClock::sql($now);
        $ids = array_map('intval', array_column($this->db->all(
            "SELECT id FROM mh_commissions WHERE status = 'PENDING' AND available_at <= ? ORDER BY available_at, id LIMIT ?",
            [$nowSql, max(1, min(2000, $limit))]
        ), 'id'));
        $done = 0;
        foreach ($ids as $id) {
            try {
                $done += $this->db->transaction(function () use ($id, $nowSql) {
                    $c = $this->db->row("SELECT * FROM mh_commissions WHERE id = ? AND status = 'PENDING' FOR UPDATE", [$id]);
                    if ($c === null) {
                        return 0;   // refunded or matured by someone else meanwhile
                    }
                    $this->ledger->postMaturity($c);
                    $this->db->exec("UPDATE mh_commissions SET status = 'AVAILABLE', matured_at = ? WHERE id = ?", [$nowSql, $id]);
                    return 1;
                });
            } catch (DbException $e) {
                if (!$e->isRetryable()) {
                    throw $e;
                }
                Logger::warning('maturity of a commission postponed (database contention)', ['commission_id' => $id]);
            }
        }
        if ($done > 0) {
            $this->audit->record(Actor::system(), 'COMMISSIONS_MATURED', 'commission', '', ['count' => $done]);
        }
        return $done;
    }
}
