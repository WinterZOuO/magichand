<?php

namespace MagicBusiness\Services;

/**
 * Read models for the dashboards and for financial inspection. Everything here is read-only. Methods that take a tutor id
 * are scoped to exactly that tutor: the tutor portal passes the id of the signed-in session, never an id from the request.
 */
final class Reports
{
    private const COMMISSION_COLUMNS = 'c.id, c.order_id, o.order_no, c.order_item_id, i.title, c.tutor_users_id, c.currency, c.gross_minor, c.platform_bps,
        c.platform_minor, c.tutor_minor, c.rule_source, c.status, c.hold_days, c.available_at, c.matured_at, c.reversed_at, c.created_at';

    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var AvideoGateway */
    private $gateway;
    /** @var Ledger */
    private $ledger;
    /** @var MembershipService */
    private $memberships;
    /** @var EntitlementService */
    private $entitlements;

    public function __construct(Db $db, Clock $clock, AvideoGateway $gateway, Ledger $ledger, MembershipService $memberships, EntitlementService $entitlements)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->gateway = $gateway;
        $this->ledger = $ledger;
        $this->memberships = $memberships;
        $this->entitlements = $entitlements;
    }

    // -------------------------------------------------------------------------- dashboards ----

    /**
     * Platform-wide numbers for one currency (administrators only: the caller checks the role).
     * @return array<string,mixed>
     */
    public function adminDashboard(string $currency): array
    {
        $orders = ['PENDING' => 0, 'PAID' => 0, 'FAILED' => 0, 'CANCELLED' => 0, 'REFUNDED' => 0];
        foreach ($this->db->all('SELECT status, COUNT(*) AS n FROM mh_orders GROUP BY status') as $r) {
            $orders[(string) $r['status']] = (int) $r['n'];
        }
        $sales = ['VIDEO' => ['count' => 0, 'gross_minor' => 0], 'MEMBERSHIP' => ['count' => 0, 'gross_minor' => 0]];
        foreach ($this->db->all(
            "SELECT i.item_type, COUNT(*) AS n, COALESCE(SUM(i.final_minor), 0) AS gross FROM mh_order_items i JOIN mh_orders o ON o.id = i.order_id
             WHERE o.status = 'PAID' AND o.currency = ? GROUP BY i.item_type",
            [$currency]
        ) as $r) {
            $sales[(string) $r['item_type']] = ['count' => (int) $r['n'], 'gross_minor' => (int) $r['gross']];
        }
        $tutors = ['APPLIED' => 0, 'APPROVED' => 0, 'REJECTED' => 0, 'SUSPENDED' => 0];
        foreach ($this->db->all('SELECT status, COUNT(*) AS n FROM mh_tutor_profiles GROUP BY status') as $r) {
            $tutors[(string) $r['status']] = (int) $r['n'];
        }
        $open = $this->db->row("SELECT COUNT(*) AS n, COALESCE(SUM(amount_minor), 0) AS amount FROM mh_payout_requests WHERE currency = ? AND status IN ('REQUESTED', 'APPROVED', 'PROCESSING')", [$currency]);
        return [
            'currency' => $currency,
            'members_total' => $this->gateway->countUsers(),
            'tutors' => $tutors,
            'applications_pending' => $tutors['APPLIED'],
            'products_published' => (int) $this->db->value("SELECT COUNT(*) FROM mh_video_products WHERE publication_status = 'PUBLISHED'"),
            'orders' => $orders,
            'video_sales' => $sales['VIDEO'],
            'membership_sales' => $sales['MEMBERSHIP'],
            'platform_revenue_minor' => $this->accountSum($currency, ['PLATFORM_REVENUE']),
            'tutor_liability_minor' => $this->accountSum($currency, ['TUTOR_PENDING', 'TUTOR_AVAILABLE', 'TUTOR_RESERVED']),
            'withdrawn_minor' => $this->accountSum($currency, ['TUTOR_WITHDRAWN']),
            'payouts_open' => ['count' => (int) $open['n'], 'amount_minor' => (int) $open['amount']],
            'payouts_awaiting_review' => (int) $this->db->value("SELECT COUNT(*) FROM mh_payout_requests WHERE status = 'REQUESTED'"),
        ];
    }

    /**
     * One tutor's own numbers.
     * @return array<string,mixed>
     */
    public function tutorDashboard(int $tutorId, string $currency): array
    {
        $videos = ['DRAFT' => 0, 'PUBLISHED' => 0, 'ARCHIVED' => 0];
        foreach ($this->db->all('SELECT publication_status AS s, COUNT(*) AS n FROM mh_video_products WHERE owner_users_id = ? GROUP BY publication_status', [$tutorId]) as $r) {
            $videos[(string) $r['s']] = (int) $r['n'];
        }
        $sales = $this->db->row(
            "SELECT COUNT(*) AS n, COALESCE(SUM(i.final_minor), 0) AS gross FROM mh_order_items i JOIN mh_orders o ON o.id = i.order_id
             WHERE i.tutor_users_id = ? AND o.status = 'PAID' AND o.currency = ?",
            [$tutorId, $currency]
        );
        $earn = $this->db->row(
            "SELECT COALESCE(SUM(CASE WHEN status <> 'REVERSED' THEN tutor_minor ELSE 0 END), 0) AS net,
                    COALESCE(SUM(CASE WHEN status = 'REVERSED' THEN tutor_minor ELSE 0 END), 0) AS reversed
             FROM mh_commissions WHERE tutor_users_id = ? AND currency = ?",
            [$tutorId, $currency]
        );
        $payouts = ['REQUESTED' => 0, 'APPROVED' => 0, 'REJECTED' => 0, 'PROCESSING' => 0, 'COMPLETED' => 0, 'FAILED' => 0];
        foreach ($this->db->all('SELECT status, COUNT(*) AS n FROM mh_payout_requests WHERE tutor_users_id = ? AND currency = ? GROUP BY status', [$tutorId, $currency]) as $r) {
            $payouts[(string) $r['status']] = (int) $r['n'];
        }
        return [
            'currency' => $currency,
            'videos' => $videos,
            'sales_count' => (int) $sales['n'],
            'sales_gross_minor' => (int) $sales['gross'],
            'earned_minor' => (int) $earn['net'],
            'refunded_minor' => (int) $earn['reversed'],
            'balances' => $this->ledger->tutorBalances($tutorId, $currency),
            'payouts' => $payouts,
        ];
    }

    /**
     * One member's own numbers.
     * @return array<string,mixed>
     */
    public function memberDashboard(int $usersId): array
    {
        $terms = $this->memberships->activeFor($usersId);
        $expires = null;
        foreach ($terms as $t) {
            if ($expires === null || (string) $t['expires_at'] > $expires) {
                $expires = (string) $t['expires_at'];
            }
        }
        $orders = ['PENDING' => 0, 'PAID' => 0, 'FAILED' => 0, 'CANCELLED' => 0, 'REFUNDED' => 0];
        foreach ($this->db->all('SELECT status, COUNT(*) AS n FROM mh_orders WHERE users_id = ? GROUP BY status', [$usersId]) as $r) {
            $orders[(string) $r['status']] = (int) $r['n'];
        }
        return [
            'membership_tier' => $this->memberships->currentTier($usersId),
            'membership_expires_at' => $expires,
            'entitlements_active' => count($this->entitlements->activeForUser($usersId)),
            'orders' => $orders,
        ];
    }

    // ------------------------------------------------------------------------------- lists ----

    /**
     * Sales of one tutor (paid and refunded items). The buyer is not shown to the tutor.
     * @return array<int,array<string,mixed>>
     */
    public function tutorSales(int $tutorId, int $limit = 50, int $offset = 0): array
    {
        return $this->db->all(
            "SELECT o.order_no, o.status AS order_status, o.paid_at, i.title, i.final_minor, i.currency, c.platform_minor, c.tutor_minor, c.status AS commission_status
             FROM mh_order_items i JOIN mh_orders o ON o.id = i.order_id LEFT JOIN mh_commissions c ON c.order_item_id = i.id
             WHERE i.tutor_users_id = ? AND o.status IN ('PAID', 'REFUNDED') ORDER BY o.id DESC LIMIT ? OFFSET ?",
            [$tutorId, $this->limit($limit), max(0, $offset)]
        );
    }

    /**
     * The commission breakdown of one tutor's sales.
     * @return array<int,array<string,mixed>>
     */
    public function tutorCommissions(int $tutorId, int $limit = 50, int $offset = 0): array
    {
        return $this->db->all(
            'SELECT ' . self::COMMISSION_COLUMNS . ' FROM mh_commissions c JOIN mh_orders o ON o.id = c.order_id JOIN mh_order_items i ON i.id = c.order_item_id
             WHERE c.tutor_users_id = ? ORDER BY c.id DESC LIMIT ? OFFSET ?',
            [$tutorId, $this->limit($limit), max(0, $offset)]
        );
    }

    /**
     * Every commission (administrators).
     * @param array{status?:string,tutor_users_id?:int} $filters
     * @return array<int,array<string,mixed>>
     */
    public function commissions(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $where = [];
        $params = [];
        if (!empty($filters['status'])) {
            $where[] = 'c.status = ?';
            $params[] = Validator::enum($filters['status'], ['PENDING', 'AVAILABLE', 'REVERSED'], 'status');
        }
        if (!empty($filters['tutor_users_id'])) {
            $where[] = 'c.tutor_users_id = ?';
            $params[] = Validator::id($filters['tutor_users_id'], 'tutor');
        }
        $params[] = $this->limit($limit);
        $params[] = max(0, $offset);
        return $this->db->all(
            'SELECT ' . self::COMMISSION_COLUMNS . ' FROM mh_commissions c JOIN mh_orders o ON o.id = c.order_id JOIN mh_order_items i ON i.id = c.order_item_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY c.id DESC LIMIT ? OFFSET ?',
            $params
        );
    }

    /**
     * Ledger transactions with their lines (administrators).
     * @param array{entry_type?:string,order_no?:string,tutor_users_id?:int} $filters
     * @return array<int,array<string,mixed>> each with 'lines'
     */
    public function transactions(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $where = [];
        $params = [];
        if (!empty($filters['entry_type'])) {
            $where[] = 't.entry_type = ?';
            $params[] = Validator::enum($filters['entry_type'], ['SALE', 'MATURITY', 'PAYOUT_RESERVE', 'PAYOUT_RELEASE', 'PAYOUT_COMPLETE', 'REFUND', 'ADJUSTMENT'], 'entry type');
        }
        if (!empty($filters['order_no'])) {
            $where[] = 'o.order_no = ?';
            $params[] = Validator::token($filters['order_no'], 6, 20, 'order');
        }
        if (!empty($filters['tutor_users_id'])) {
            $where[] = 'EXISTS (SELECT 1 FROM mh_wallet_ledger l2 JOIN mh_wallet_accounts a2 ON a2.id = l2.account_id WHERE l2.txn_id = t.id AND a2.owner_users_id = ?)';
            $params[] = Validator::id($filters['tutor_users_id'], 'tutor');
        }
        $params[] = $this->limit($limit);
        $params[] = max(0, $offset);
        $txns = $this->db->all(
            'SELECT t.id, t.txn_key, t.entry_type, t.currency, t.line_count, t.order_id, o.order_no, t.payout_id, t.memo, t.created_at
             FROM mh_ledger_txns t LEFT JOIN mh_orders o ON o.id = t.order_id' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY t.id DESC LIMIT ? OFFSET ?',
            $params
        );
        return $this->withLines($txns);
    }

    /**
     * Members with their business roles (administrators).
     * @return array<int,array<string,mixed>>
     */
    public function members(?string $query, int $limit = 50, int $offset = 0): array
    {
        $users = $this->gateway->searchUsers((string) $query, $limit, $offset);
        if (!$users) {
            return [];
        }
        $ids = array_map('intval', array_column($users, 'id'));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $roles = [];
        foreach ($this->db->all("SELECT users_id, role, status FROM mh_user_roles WHERE users_id IN ($marks)", $ids) as $r) {
            $roles[(int) $r['users_id']][(string) $r['role']] = (string) $r['status'];
        }
        $out = [];
        foreach ($users as $u) {
            $id = (int) $u['id'];
            $out[] = [
                'users_id' => $id, 'login' => (string) $u['user'], 'name' => (string) ($u['name'] ?? ''), 'email' => (string) ($u['email'] ?? ''),
                'created' => (string) ($u['created'] ?? ''), 'avideo_admin' => (int) ($u['isAdmin'] ?? 0) === 1,
                'tutor_status' => $roles[$id]['TUTOR'] ?? null, 'admin_role' => ($roles[$id]['ADMIN'] ?? null) === 'ACTIVE',
            ];
        }
        return $out;
    }

    /**
     * Everything recorded about one order (administrators): payments, provider events, commission, ledger entries.
     * @return array<string,mixed>
     */
    public function orderTrail(int $orderId): array
    {
        $txns = $this->db->all(
            'SELECT t.id, t.txn_key, t.entry_type, t.currency, t.line_count, t.order_id, NULL AS order_no, t.payout_id, t.memo, t.created_at FROM mh_ledger_txns t WHERE t.order_id = ? ORDER BY t.id',
            [$orderId]
        );
        return [
            'payments' => $this->db->all('SELECT id, kind, provider, provider_session_id, provider_txn_id, amount_minor, currency, status, failure_code, created_at, settled_at FROM mh_payments WHERE order_id = ? ORDER BY id', [$orderId]),
            'events' => $this->db->all('SELECT id, provider, provider_event_id, event_type, outcome, detail, received_at FROM mh_payment_events WHERE order_id = ? ORDER BY id', [$orderId]),
            'commissions' => $this->db->all('SELECT ' . self::COMMISSION_COLUMNS . ' FROM mh_commissions c JOIN mh_orders o ON o.id = c.order_id JOIN mh_order_items i ON i.id = c.order_item_id WHERE c.order_id = ? ORDER BY c.id', [$orderId]),
            'ledger' => $this->withLines($txns),
        ];
    }

    // ---------------------------------------------------------------------------- internals ----

    /** @param string[] $types */
    private function accountSum(string $currency, array $types): int
    {
        $marks = implode(',', array_fill(0, count($types), '?'));
        return (int) $this->db->value(
            "SELECT COALESCE(SUM(l.amount), 0) FROM mh_wallet_ledger l JOIN mh_wallet_accounts a ON a.id = l.account_id WHERE a.currency = ? AND a.account_type IN ($marks)",
            array_merge([$currency], $types)
        );
    }

    /**
     * @param array<int,array<string,mixed>> $txns
     * @return array<int,array<string,mixed>>
     */
    private function withLines(array $txns): array
    {
        if (!$txns) {
            return [];
        }
        $ids = array_map('intval', array_column($txns, 'id'));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $lines = [];
        foreach ($this->db->all(
            "SELECT l.txn_id, l.line_no, a.account_type, a.owner_users_id, l.amount FROM mh_wallet_ledger l JOIN mh_wallet_accounts a ON a.id = l.account_id
             WHERE l.txn_id IN ($marks) ORDER BY l.txn_id, l.line_no",
            $ids
        ) as $l) {
            $lines[(int) $l['txn_id']][] = ['account_type' => (string) $l['account_type'], 'owner_users_id' => (int) $l['owner_users_id'], 'amount' => (int) $l['amount']];
        }
        foreach ($txns as &$t) {
            $t['lines'] = $lines[(int) $t['id']] ?? [];
        }
        unset($t);
        return $txns;
    }

    private function limit(int $limit): int
    {
        return max(1, min(200, $limit));
    }
}
