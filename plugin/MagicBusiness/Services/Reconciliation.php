<?php

namespace MagicBusiness\Services;

/**
 * Read-only consistency check of the money side. Every check states what it compared; a failing check lists the first
 * offending rows. Run on demand by an admin, by `php install/job.php reconcile`, and after each acceptance run.
 */
final class Reconciliation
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

    /** @return array{ok:bool,generated_at:string,checks:array<int,array{name:string,ok:bool,detail:string}>} */
    public function run(): array
    {
        $checks = [
            $this->check('every ledger transaction balances to zero and has its declared number of lines', function () {
                $bad = $this->db->all(
                    'SELECT t.id FROM mh_ledger_txns t LEFT JOIN mh_wallet_ledger l ON l.txn_id = t.id GROUP BY t.id, t.line_count
                     HAVING COALESCE(SUM(l.amount), 0) <> 0 OR COUNT(l.id) <> t.line_count LIMIT 10'
                );
                return $bad ? 'unbalanced ledger transactions: ' . implode(',', array_column($bad, 'id')) : null;
            }),
            $this->check('the sum of all ledger lines is zero', function () {
                $sum = (int) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM mh_wallet_ledger');
                return $sum === 0 ? null : 'ledger total is ' . $sum;
            }),
            $this->check('net cash received equals the total of paid orders (per currency)', function () {
                $problems = [];
                $external = $this->db->all(
                    "SELECT a.currency, COALESCE(SUM(l.amount), 0) AS bal FROM mh_wallet_accounts a LEFT JOIN mh_wallet_ledger l ON l.account_id = a.id
                     WHERE a.account_type = 'EXTERNAL' GROUP BY a.currency"
                );
                $paid = $this->db->all("SELECT currency, COALESCE(SUM(total_minor), 0) AS total FROM mh_orders WHERE status = 'PAID' GROUP BY currency");
                $map = [];
                foreach ($paid as $p) {
                    $map[$p['currency']] = (int) $p['total'];
                }
                foreach ($external as $e) {
                    $expected = $map[$e['currency']] ?? 0;
                    if (-((int) $e['bal']) !== $expected) {
                        $problems[] = $e['currency'] . ': ledger ' . (-((int) $e['bal'])) . ' vs orders ' . $expected;
                    }
                    unset($map[$e['currency']]);
                }
                foreach ($map as $currency => $total) {
                    if ($total !== 0) {
                        $problems[] = $currency . ': orders ' . $total . ' but no ledger account';
                    }
                }
                return $problems ? implode('; ', $problems) : null;
            }),
            $this->check('every paid or refunded order item has a commission snapshot and a sale ledger transaction', function () {
                $bad = $this->db->all(
                    "SELECT i.id FROM mh_order_items i JOIN mh_orders o ON o.id = i.order_id
                     LEFT JOIN mh_commissions c ON c.order_item_id = i.id LEFT JOIN mh_ledger_txns t ON t.txn_key = CONCAT('sale:', i.id)
                     WHERE o.status IN ('PAID', 'REFUNDED') AND (c.id IS NULL OR t.id IS NULL) LIMIT 10"
                );
                return $bad ? 'order items without commission or sale entry: ' . implode(',', array_column($bad, 'id')) : null;
            }),
            $this->check('order items add up to the order total and every commission split adds up to its item', function () {
                $a = $this->db->all('SELECT o.id FROM mh_orders o JOIN mh_order_items i ON i.order_id = o.id GROUP BY o.id, o.total_minor HAVING SUM(i.final_minor) <> o.total_minor LIMIT 10');
                $b = $this->db->all('SELECT c.id FROM mh_commissions c JOIN mh_order_items i ON i.id = c.order_item_id WHERE c.platform_minor + c.tutor_minor <> i.final_minor OR c.gross_minor <> i.final_minor LIMIT 10');
                $msg = [];
                if ($a) {
                    $msg[] = 'orders with items not matching the total: ' . implode(',', array_column($a, 'id'));
                }
                if ($b) {
                    $msg[] = 'commissions not matching their item: ' . implode(',', array_column($b, 'id'));
                }
                return $msg ? implode('; ', $msg) : null;
            }),
            $this->check('each tutor: pending balance equals the commissions still in the hold period', function () {
                return $this->compareTutor(
                    "SELECT a.owner_users_id AS tutor, a.currency, COALESCE(SUM(l.amount), 0) AS v FROM mh_wallet_accounts a LEFT JOIN mh_wallet_ledger l ON l.account_id = a.id
                     WHERE a.account_type = 'TUTOR_PENDING' GROUP BY a.owner_users_id, a.currency",
                    "SELECT tutor_users_id AS tutor, currency, SUM(tutor_minor) AS v FROM mh_commissions WHERE status = 'PENDING' AND tutor_users_id > 0 GROUP BY tutor_users_id, currency"
                );
            }),
            $this->check('each tutor: pending + available + reserved + withdrawn equals all earnings not refunded', function () {
                return $this->compareTutor(
                    "SELECT a.owner_users_id AS tutor, a.currency, COALESCE(SUM(l.amount), 0) AS v FROM mh_wallet_accounts a LEFT JOIN mh_wallet_ledger l ON l.account_id = a.id
                     WHERE a.account_type IN ('TUTOR_PENDING', 'TUTOR_AVAILABLE', 'TUTOR_RESERVED', 'TUTOR_WITHDRAWN') GROUP BY a.owner_users_id, a.currency",
                    "SELECT tutor_users_id AS tutor, currency, SUM(tutor_minor) AS v FROM mh_commissions WHERE status IN ('PENDING', 'AVAILABLE') AND tutor_users_id > 0 GROUP BY tutor_users_id, currency"
                );
            }),
            $this->check('each tutor: reserved equals open payout requests, withdrawn equals completed payouts', function () {
                $a = $this->compareTutor(
                    "SELECT a.owner_users_id AS tutor, a.currency, COALESCE(SUM(l.amount), 0) AS v FROM mh_wallet_accounts a LEFT JOIN mh_wallet_ledger l ON l.account_id = a.id
                     WHERE a.account_type = 'TUTOR_RESERVED' GROUP BY a.owner_users_id, a.currency",
                    "SELECT tutor_users_id AS tutor, currency, SUM(amount_minor) AS v FROM mh_payout_requests WHERE status IN ('REQUESTED', 'APPROVED', 'PROCESSING') GROUP BY tutor_users_id, currency"
                );
                $b = $this->compareTutor(
                    "SELECT a.owner_users_id AS tutor, a.currency, COALESCE(SUM(l.amount), 0) AS v FROM mh_wallet_accounts a LEFT JOIN mh_wallet_ledger l ON l.account_id = a.id
                     WHERE a.account_type = 'TUTOR_WITHDRAWN' GROUP BY a.owner_users_id, a.currency",
                    "SELECT tutor_users_id AS tutor, currency, SUM(amount_minor) AS v FROM mh_payout_requests WHERE status = 'COMPLETED' GROUP BY tutor_users_id, currency"
                );
                return $a === null && $b === null ? null : trim((string) $a . ' ' . (string) $b);
            }),
        ];
        $ok = true;
        foreach ($checks as $c) {
            $ok = $ok && $c['ok'];
        }
        return ['ok' => $ok, 'generated_at' => SystemClock::sql($this->clock->now()), 'checks' => $checks];
    }

    /** @param callable():?string $fn returns null when fine, else the problem text */
    private function check(string $name, callable $fn): array
    {
        try {
            $problem = $fn();
        } catch (\Throwable $e) {
            $problem = 'check could not run: ' . get_class($e);
            Logger::error('reconciliation check failed to run', ['check' => $name, 'message' => $e->getMessage()]);
        }
        return ['name' => $name, 'ok' => $problem === null, 'detail' => $problem ?? 'consistent'];
    }

    /** Compare two per-(tutor, currency) sums; a missing side counts as zero. */
    private function compareTutor(string $ledgerSql, string $expectedSql): ?string
    {
        $left = [];
        foreach ($this->db->all($ledgerSql) as $r) {
            $left[$r['tutor'] . '/' . $r['currency']] = (int) $r['v'];
        }
        $right = [];
        foreach ($this->db->all($expectedSql) as $r) {
            $right[$r['tutor'] . '/' . $r['currency']] = (int) $r['v'];
        }
        $problems = [];
        foreach (array_unique(array_merge(array_keys($left), array_keys($right))) as $key) {
            $l = $left[$key] ?? 0;
            $r = $right[$key] ?? 0;
            if ($l !== $r) {
                $problems[] = "tutor/currency $key: ledger $l vs records $r";
            }
        }
        return $problems ? implode('; ', array_slice($problems, 0, 10)) : null;
    }
}
