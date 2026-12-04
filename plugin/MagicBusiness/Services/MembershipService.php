<?php

namespace MagicBusiness\Services;

/**
 * Fixed-term, non-auto-renewing memberships. A renewal is a new purchase of the same tier: its term starts when the
 * current term of that tier ends (so paying early never wastes days), otherwise at payment time.
 */
final class MembershipService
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
     * Create the membership term bought by a paid MEMBERSHIP order item (inside the settlement transaction).
     * UNIQUE(order_item_id) makes a second grant for the same item impossible.
     * @param array<string,mixed> $item row of mh_order_items
     */
    public function grantFromOrderItem(array $item, int $usersId, \DateTimeImmutable $paidAt): int
    {
        if (($item['item_type'] ?? '') !== 'MEMBERSHIP' || empty($item['plan_id']) || empty($item['term_interval']) || empty($item['tier_level'])) {
            throw new \InvalidArgumentException('not a membership item');
        }
        $tier = (int) $item['tier_level'];
        $latest = $this->db->value(
            "SELECT MAX(expires_at) FROM mh_memberships WHERE users_id = ? AND tier_level = ? AND status = 'ACTIVE' AND expires_at > ?",
            [$usersId, $tier, SystemClock::sql($paidAt)]
        );
        $start = $latest === null ? $paidAt : max($paidAt, SystemClock::parse((string) $latest));
        $end = Money::addInterval($start, (string) $item['term_interval']);
        try {
            return $this->db->insert(
                "INSERT INTO mh_memberships (users_id, plan_id, order_item_id, tier_level, starts_at, expires_at, status, created_at) VALUES (?, ?, ?, ?, ?, ?, 'ACTIVE', ?)",
                [$usersId, (int) $item['plan_id'], (int) $item['id'], $tier, SystemClock::sql($start), SystemClock::sql($end), SystemClock::sql($paidAt)]
            );
        } catch (DbException $e) {
            if ($e->isDuplicateKey()) {
                throw ServiceException::conflict('Membership already granted for this order item');
            }
            throw $e;
        }
    }

    /** Refund path: end the terms bought by an order. @return int number of revoked terms */
    public function revokeForOrder(int $orderId, \DateTimeImmutable $at): int
    {
        return $this->db->exec(
            "UPDATE mh_memberships SET status = 'REVOKED', revoked_at = ?
             WHERE status = 'ACTIVE' AND order_item_id IN (SELECT id FROM mh_order_items WHERE order_id = ?)",
            [SystemClock::sql($at), $orderId]
        );
    }

    /**
     * Terms that are running now or queued (renewals), with the plan name.
     * @return array<int,array<string,mixed>>
     */
    public function activeFor(int $usersId, ?\DateTimeImmutable $now = null): array
    {
        return $this->db->all(
            "SELECT m.*, p.name AS plan_name, p.code AS plan_code FROM mh_memberships m JOIN mh_membership_plans p ON p.id = m.plan_id
             WHERE m.users_id = ? AND m.status = 'ACTIVE' AND m.expires_at > ? ORDER BY m.starts_at",
            [$usersId, SystemClock::sql($now ?? $this->clock->now())]
        );
    }

    /**
     * Every term the member ever bought, newest first (including revoked and expired ones).
     * @return array<int,array<string,mixed>>
     */
    public function historyFor(int $usersId, int $limit = 100): array
    {
        return $this->db->all(
            'SELECT m.*, p.name AS plan_name FROM mh_memberships m JOIN mh_membership_plans p ON p.id = m.plan_id WHERE m.users_id = ? ORDER BY m.id DESC LIMIT ?',
            [$usersId, max(1, min(200, $limit))]
        );
    }

    /** Highest tier running at this moment (0 = Basic, which is free and implicit). */
    public function currentTier(int $usersId, ?\DateTimeImmutable $now = null): int
    {
        $nowSql = SystemClock::sql($now ?? $this->clock->now());
        return (int) $this->db->value(
            "SELECT COALESCE(MAX(tier_level), 0) FROM mh_memberships WHERE users_id = ? AND status = 'ACTIVE' AND starts_at <= ? AND expires_at > ?",
            [$usersId, $nowSql, $nowSql]
        );
    }
}
