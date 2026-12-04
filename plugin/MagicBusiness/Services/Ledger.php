<?php

namespace MagicBusiness\Services;

/**
 * The financial source of truth: an append-only, balanced, double-entry ledger in integer minor units.
 *
 * Accounts (per currency): TUTOR_PENDING (earned, in the hold period), TUTOR_AVAILABLE (can be withdrawn),
 * TUTOR_RESERVED (locked by an open payout request), TUTOR_WITHDRAWN (paid out, memo), PLATFORM_REVENUE, and
 * EXTERNAL (the outside world; its balance is minus the net cash received from customers).
 * Amounts are signed; every transaction sums to zero. Balances are never stored, they are SUM(amount).
 * Transactions are idempotent by txn_key (a retry returns the stored transaction), and the database rejects any
 * UPDATE/DELETE of ledger rows (triggers). Corrections are compensating transactions.
 */
final class Ledger
{
    public const TUTOR_PENDING = 'TUTOR_PENDING';
    public const TUTOR_AVAILABLE = 'TUTOR_AVAILABLE';
    public const TUTOR_RESERVED = 'TUTOR_RESERVED';
    public const TUTOR_WITHDRAWN = 'TUTOR_WITHDRAWN';
    public const PLATFORM_REVENUE = 'PLATFORM_REVENUE';
    public const EXTERNAL = 'EXTERNAL';

    private const TUTOR_TYPES = [self::TUTOR_PENDING, self::TUTOR_AVAILABLE, self::TUTOR_RESERVED, self::TUTOR_WITHDRAWN];
    private const ENTRY_TYPES = ['SALE', 'MATURITY', 'PAYOUT_RESERVE', 'PAYOUT_RELEASE', 'PAYOUT_COMPLETE', 'REFUND', 'ADJUSTMENT'];

    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;

    public function __construct(Db $db, Clock $clock)
    {
        $this->db = $db;
        $this->clock = $clock;
    }

    /** Id of the account, created on first use. Tutor accounts need the tutor's users.id; platform and external use 0. */
    public function account(int $ownerUsersId, string $type, string $currency): int
    {
        if (in_array($type, self::TUTOR_TYPES, true) ? $ownerUsersId <= 0 : $ownerUsersId !== 0) {
            throw new \InvalidArgumentException('account owner does not fit the account type');
        }
        if (!in_array($type, array_merge(self::TUTOR_TYPES, [self::PLATFORM_REVENUE, self::EXTERNAL]), true) || !Money::isSupportedCurrency($currency)) {
            throw new \InvalidArgumentException('unknown account type or currency');
        }
        $find = 'SELECT id FROM mh_wallet_accounts WHERE owner_users_id = ? AND account_type = ? AND currency = ?';
        $row = $this->db->row($find, [$ownerUsersId, $type, $currency]);
        if ($row !== null) {
            return (int) $row['id'];
        }
        try {
            return $this->db->insert(
                'INSERT INTO mh_wallet_accounts (owner_users_id, account_type, currency, created_at) VALUES (?, ?, ?, ?)',
                [$ownerUsersId, $type, $currency, SystemClock::sql($this->clock->now())]
            );
        } catch (DbException $e) {
            if (!$e->isDuplicateKey()) {
                throw $e;
            }
            // Created concurrently: a locking read sees the committed row even inside an older snapshot.
            $row = $this->db->row($find . ' LOCK IN SHARE MODE', [$ownerUsersId, $type, $currency]);
            if ($row === null) {
                throw $e;
            }
            return (int) $row['id'];
        }
    }

    /**
     * Post one balanced transaction. Idempotent: the same key again returns the stored transaction (and fails loudly
     * if the key is being reused for different content).
     * @param array<int,array{0:int,1:int}> $lines [accountId, signedAmountMinor] pairs, at least two, summing to zero
     * @param array{order_id?:int,order_item_id?:int,payout_id?:int} $refs
     * @return array{id:int,created:bool}
     */
    public function post(string $txnKey, string $entryType, string $currency, array $lines, array $refs = [], ?string $memo = null, ?int $createdBy = null): array
    {
        if (!preg_match('/^[A-Za-z0-9:_-]{3,80}$/', $txnKey)) {
            throw new \InvalidArgumentException('invalid ledger transaction key');
        }
        if (!in_array($entryType, self::ENTRY_TYPES, true) || !Money::isSupportedCurrency($currency)) {
            throw new \InvalidArgumentException('invalid ledger entry type or currency');
        }
        if (count($lines) < 2 || count($lines) > 20) {
            throw new \InvalidArgumentException('a ledger transaction needs between 2 and 20 lines');
        }
        $sum = 0;
        $clean = [];
        foreach (array_values($lines) as $line) {
            [$accountId, $amount] = $line;
            if (!is_int($accountId) || $accountId <= 0 || !is_int($amount) || $amount === 0 || abs($amount) > Money::MAX_MINOR) {
                throw new \InvalidArgumentException('invalid ledger line');
            }
            $sum += $amount;
            $clean[] = [$accountId, $amount];
        }
        if ($sum !== 0) {
            throw new \InvalidArgumentException('unbalanced ledger transaction (sum ' . $sum . ')');
        }
        return $this->db->transaction(function () use ($txnKey, $entryType, $currency, $clean, $refs, $memo, $createdBy) {
            $ids = array_values(array_unique(array_column($clean, 0)));
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $fit = (int) $this->db->value("SELECT COUNT(*) FROM mh_wallet_accounts WHERE currency = ? AND id IN ($marks)", array_merge([$currency], $ids));
            if ($fit !== count($ids)) {
                throw new \InvalidArgumentException('ledger line uses an account of another currency or an unknown account');
            }
            $now = SystemClock::sql($this->clock->now());
            try {
                $txnId = $this->db->insert(
                    'INSERT INTO mh_ledger_txns (txn_key, entry_type, currency, line_count, order_id, order_item_id, payout_id, memo, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$txnKey, $entryType, $currency, count($clean), $refs['order_id'] ?? null, $refs['order_item_id'] ?? null, $refs['payout_id'] ?? null,
                        $memo === null ? null : substr($memo, 0, 255), $createdBy, $now]
                );
            } catch (DbException $e) {
                if (!$e->isDuplicateKey()) {
                    throw $e;
                }
                $existing = $this->db->row('SELECT id FROM mh_ledger_txns WHERE txn_key = ? LOCK IN SHARE MODE', [$txnKey]);
                if ($existing === null) {
                    throw $e;
                }
                $stored = $this->db->all('SELECT account_id, amount FROM mh_wallet_ledger WHERE txn_id = ? ORDER BY line_no', [$existing['id']]);
                $same = count($stored) === count($clean);
                foreach ($stored as $i => $s) {
                    $same = $same && isset($clean[$i]) && (int) $s['account_id'] === $clean[$i][0] && (int) $s['amount'] === $clean[$i][1];
                }
                if (!$same) {
                    throw new \LogicException('ledger transaction key ' . $txnKey . ' reused with different content');
                }
                return ['id' => (int) $existing['id'], 'created' => false];
            }
            foreach ($clean as $i => [$accountId, $amount]) {
                $this->db->insert('INSERT INTO mh_wallet_ledger (txn_id, line_no, account_id, amount, created_at) VALUES (?, ?, ?, ?, ?)', [$txnId, $i + 1, $accountId, $amount, $now]);
            }
            return ['id' => $txnId, 'created' => true];
        });
    }

    /**
     * Balance = SUM of the account's lines. $locking = true reads the latest committed lines and locks them, which a
     * decision that spends the balance (payout request) needs: a plain read inside a transaction may use an older snapshot.
     */
    public function balance(int $accountId, bool $locking = false): int
    {
        return (int) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM mh_wallet_ledger WHERE account_id = ?' . ($locking ? ' FOR UPDATE' : ''), [$accountId]);
    }

    /** @return array{pending:int,available:int,reserved:int,withdrawn:int} */
    public function tutorBalances(int $tutorUsersId, string $currency): array
    {
        $out = ['pending' => 0, 'available' => 0, 'reserved' => 0, 'withdrawn' => 0];
        $map = [self::TUTOR_PENDING => 'pending', self::TUTOR_AVAILABLE => 'available', self::TUTOR_RESERVED => 'reserved', self::TUTOR_WITHDRAWN => 'withdrawn'];
        $rows = $this->db->all(
            'SELECT a.account_type, COALESCE(SUM(l.amount), 0) AS bal FROM mh_wallet_accounts a LEFT JOIN mh_wallet_ledger l ON l.account_id = a.id
             WHERE a.owner_users_id = ? AND a.currency = ? GROUP BY a.account_type',
            [$tutorUsersId, $currency]
        );
        foreach ($rows as $r) {
            if (isset($map[$r['account_type']])) {
                $out[$map[$r['account_type']]] = (int) $r['bal'];
            }
        }
        return $out;
    }

    /**
     * The tutor's own statement: lines on the tutor's accounts only (never the platform or external side).
     * @return array<int,array<string,mixed>>
     */
    public function statement(int $tutorUsersId, string $currency, int $limit = 50, int $offset = 0): array
    {
        return $this->db->all(
            'SELECT l.id, l.created_at, a.account_type, l.amount, t.entry_type, t.order_id, t.order_item_id, t.payout_id, t.memo
             FROM mh_wallet_ledger l JOIN mh_wallet_accounts a ON a.id = l.account_id JOIN mh_ledger_txns t ON t.id = l.txn_id
             WHERE a.owner_users_id = ? AND a.currency = ? ORDER BY l.id DESC LIMIT ? OFFSET ?',
            [$tutorUsersId, $currency, max(1, min(500, $limit)), max(0, $offset)]
        );
    }

    // ---------------------------------------------------------------- business postings ----

    /** A paid order item: customer money in, platform share to revenue, tutor share to the pending (hold) account. */
    public function postSale(array $commission): array
    {
        $cur = (string) $commission['currency'];
        $lines = [[$this->account(0, self::EXTERNAL, $cur), -(int) $commission['gross_minor']]];
        if ((int) $commission['platform_minor'] > 0) {
            $lines[] = [$this->account(0, self::PLATFORM_REVENUE, $cur), (int) $commission['platform_minor']];
        }
        if ((int) $commission['tutor_minor'] > 0) {
            $lines[] = [$this->account((int) $commission['tutor_users_id'], self::TUTOR_PENDING, $cur), (int) $commission['tutor_minor']];
        }
        return $this->post('sale:' . $commission['order_item_id'], 'SALE', $cur, $lines, ['order_id' => (int) $commission['order_id'], 'order_item_id' => (int) $commission['order_item_id']]);
    }

    /** End of the hold period: pending becomes available. */
    public function postMaturity(array $commission): array
    {
        $cur = (string) $commission['currency'];
        $tutor = (int) $commission['tutor_users_id'];
        $amount = (int) $commission['tutor_minor'];
        return $this->post('mature:' . $commission['id'], 'MATURITY', $cur, [
            [$this->account($tutor, self::TUTOR_PENDING, $cur), -$amount],
            [$this->account($tutor, self::TUTOR_AVAILABLE, $cur), $amount],
        ], ['order_id' => (int) $commission['order_id'], 'order_item_id' => (int) $commission['order_item_id']]);
    }

    /** Refund of an order item: compensating entry; the tutor side is taken from wherever the earning currently sits. */
    public function postRefund(array $commission): array
    {
        $cur = (string) $commission['currency'];
        $lines = [[$this->account(0, self::EXTERNAL, $cur), (int) $commission['gross_minor']]];
        if ((int) $commission['platform_minor'] > 0) {
            $lines[] = [$this->account(0, self::PLATFORM_REVENUE, $cur), -(int) $commission['platform_minor']];
        }
        if ((int) $commission['tutor_minor'] > 0) {
            $from = $commission['status'] === 'PENDING' ? self::TUTOR_PENDING : self::TUTOR_AVAILABLE;
            $lines[] = [$this->account((int) $commission['tutor_users_id'], $from, $cur), -(int) $commission['tutor_minor']];
        }
        return $this->post('refund:' . $commission['order_item_id'], 'REFUND', $cur, $lines, ['order_id' => (int) $commission['order_id'], 'order_item_id' => (int) $commission['order_item_id']]);
    }

    public function postPayoutReserve(array $payout): array
    {
        return $this->payoutMove($payout, 'reserve', 'PAYOUT_RESERVE', self::TUTOR_AVAILABLE, self::TUTOR_RESERVED);
    }

    public function postPayoutRelease(array $payout): array
    {
        return $this->payoutMove($payout, 'release', 'PAYOUT_RELEASE', self::TUTOR_RESERVED, self::TUTOR_AVAILABLE);
    }

    public function postPayoutComplete(array $payout): array
    {
        return $this->payoutMove($payout, 'complete', 'PAYOUT_COMPLETE', self::TUTOR_RESERVED, self::TUTOR_WITHDRAWN);
    }

    private function payoutMove(array $payout, string $step, string $entryType, string $from, string $to): array
    {
        $cur = (string) $payout['currency'];
        $tutor = (int) $payout['tutor_users_id'];
        $amount = (int) $payout['amount_minor'];
        return $this->post('payout:' . $payout['id'] . ':' . $step, $entryType, $cur, [
            [$this->account($tutor, $from, $cur), -$amount],
            [$this->account($tutor, $to, $cur), $amount],
        ], ['payout_id' => (int) $payout['id']]);
    }
}
