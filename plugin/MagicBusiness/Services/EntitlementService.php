<?php

namespace MagicBusiness\Services;

/**
 * THE central access decision (spec 1.4). Pure function of database rows and an injected clock:
 *   owner -> admin -> product must exist -> PUBLISHED/ARCHIVED rules -> free -> entitlement (permanent or unexpired
 *   time-limited) -> membership tier -> deny.
 * Fails closed: any error while deciding is a denial. Delivery-agnostic: the hooks (page/API and direct file) both
 * call decide().
 *
 * Publication semantics: DRAFT = owner and admins only. PUBLISHED = sellable, free and membership access work.
 * ARCHIVED = no new sales, free and membership access stop, but existing entitlements (bought or granted) keep working.
 */
final class EntitlementService
{
    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var AvideoGateway */
    private $gateway;
    /** @var RoleService */
    private $roles;
    /** @var AuditLog */
    private $audit;

    public function __construct(Db $db, Clock $clock, AvideoGateway $gateway, RoleService $roles, AuditLog $audit)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->gateway = $gateway;
        $this->roles = $roles;
        $this->audit = $audit;
    }

    public function decide(int $usersId, int $videosId, ?\DateTimeImmutable $now = null): Decision
    {
        try {
            return $this->evaluate($usersId, $videosId, $now ?? $this->clock->now());
        } catch (\Throwable $e) {
            Logger::error('entitlement decision failed, denying', ['users_id' => $usersId, 'videos_id' => $videosId, 'exception' => get_class($e), 'message' => $e->getMessage()]);
            return Decision::deny(Decision::ERROR);
        }
    }

    private function evaluate(int $usersId, int $videosId, \DateTimeImmutable $now): Decision
    {
        if ($videosId <= 0) {
            return Decision::deny(Decision::NO_PRODUCT);
        }
        if ($usersId > 0 && $this->roles->resolve($usersId)->isAdmin) {
            return Decision::allow(Decision::ADMIN);
        }
        $product = $this->db->row('SELECT * FROM mh_video_products WHERE videos_id = ?', [$videosId]);
        if ($product === null) {
            // Not configured for sale: only the uploader may see it (a tutor previewing a fresh upload).
            if ($usersId > 0) {
                $video = $this->gateway->video($videosId);
                if ($video !== null && $video['users_id'] === $usersId) {
                    return Decision::allow(Decision::OWNER);
                }
            }
            return Decision::deny(Decision::NO_PRODUCT);
        }
        if ($usersId > 0 && (int) $product['owner_users_id'] === $usersId) {
            return Decision::allow(Decision::OWNER);
        }
        if ($usersId <= 0) {
            return Decision::deny(Decision::ANONYMOUS);
        }
        $status = (string) $product['publication_status'];
        if ($status === 'DRAFT') {
            return Decision::deny(Decision::NOT_PUBLISHED);
        }
        $nowSql = SystemClock::sql($now);

        // 1. Entitlements (purchases and admin grants): permanent beats timed, later expiry beats earlier.
        $best = $this->db->row(
            "SELECT source_type, expires_at FROM mh_entitlements
             WHERE users_id = ? AND videos_id = ? AND status = 'ACTIVE' AND (expires_at IS NULL OR expires_at > ?)
             ORDER BY (expires_at IS NULL) DESC, expires_at DESC LIMIT 1",
            [$usersId, $videosId, $nowSql]
        );
        if ($best !== null) {
            $expires = $best['expires_at'] === null ? null : SystemClock::parse((string) $best['expires_at']);
            if ($best['source_type'] === 'ADMIN_GRANT') {
                return Decision::allow(Decision::ADMIN_GRANT, $expires);
            }
            return Decision::allow($expires === null ? Decision::PURCHASE_PERMANENT : Decision::PURCHASE_TIMED, $expires);
        }

        // 2. Free and membership access exist only while the product is on sale (PUBLISHED).
        if ($status === 'PUBLISHED') {
            if ((int) $product['is_free'] === 1) {
                return Decision::allow(Decision::FREE);
            }
            if ($product['required_tier'] !== null) {
                $m = $this->db->row(
                    "SELECT expires_at FROM mh_memberships
                     WHERE users_id = ? AND status = 'ACTIVE' AND tier_level >= ? AND starts_at <= ? AND expires_at > ?
                     ORDER BY expires_at DESC LIMIT 1",
                    [$usersId, (int) $product['required_tier'], $nowSql, $nowSql]
                );
                if ($m !== null) {
                    return Decision::allow(Decision::MEMBERSHIP, SystemClock::parse((string) $m['expires_at']));
                }
            }
        } else {
            // ARCHIVED and no entitlement: nothing else grants access.
            return Decision::deny($this->whyNoEntitlement($usersId, $videosId, $nowSql));
        }
        return Decision::deny($this->whyNoEntitlement($usersId, $videosId, $nowSql));
    }

    /** Most informative denial reason: REVOKED or EXPIRED history, else NO_ENTITLEMENT. */
    private function whyNoEntitlement(int $usersId, int $videosId, string $nowSql): string
    {
        $row = $this->db->row(
            "SELECT SUM(status = 'REVOKED') AS revoked, SUM(status = 'ACTIVE' AND expires_at IS NOT NULL AND expires_at <= ?) AS expired
             FROM mh_entitlements WHERE users_id = ? AND videos_id = ?",
            [$nowSql, $usersId, $videosId]
        );
        if ($row !== null && (int) $row['revoked'] > 0) {
            return Decision::REVOKED;
        }
        if ($row !== null && (int) $row['expired'] > 0) {
            return Decision::EXPIRED;
        }
        return Decision::NO_ENTITLEMENT;
    }

    // ------------------------------------------------------------------ grants and revocation ----

    /**
     * Grant the entitlement bought by a paid VIDEO order item (called inside the settlement transaction).
     * UNIQUE(order_item_id) makes a second grant for the same item impossible.
     * @param array<string,mixed> $item row of mh_order_items
     */
    public function grantFromOrderItem(array $item, int $usersId, \DateTimeImmutable $paidAt): int
    {
        if (($item['item_type'] ?? '') !== 'VIDEO' || empty($item['videos_id'])) {
            throw new \InvalidArgumentException('not a video item');
        }
        $expires = null;
        if (($item['purchase_type'] ?? '') === 'TIME_LIMITED') {
            $days = (int) $item['access_days'];
            if ($days < 1) {
                throw new \InvalidArgumentException('time-limited item without access days');
            }
            $expires = SystemClock::sql($paidAt->modify('+' . $days . ' days'));
        }
        try {
            return $this->db->insert(
                "INSERT INTO mh_entitlements (users_id, videos_id, source_type, order_item_id, granted_at, expires_at, status) VALUES (?, ?, 'PURCHASE', ?, ?, ?, 'ACTIVE')",
                [$usersId, (int) $item['videos_id'], (int) $item['id'], SystemClock::sql($paidAt), $expires]
            );
        } catch (DbException $e) {
            if ($e->isDuplicateKey()) {
                throw ServiceException::conflict('Entitlement already granted for this order item');
            }
            throw $e;
        }
    }

    /** Explicit administrative override (spec 1.4 item 5). $days null = permanent. */
    public function adminGrant(Actor $admin, int $usersId, int $videosId, ?int $days, ?string $reason): int
    {
        if (!$admin->isAdmin()) {
            throw ServiceException::forbidden();
        }
        $usersId = Validator::id($usersId, 'user');
        $videosId = Validator::id($videosId, 'video');
        $days = $days === null ? null : Validator::intRange($days, 1, 3650, 'days');
        $reason = Validator::optionalText($reason, 200, 'reason');
        if ($this->gateway->user($usersId) === null) {
            throw ServiceException::notFound('User not found');
        }
        if ($this->db->row('SELECT id FROM mh_video_products WHERE videos_id = ?', [$videosId]) === null) {
            throw ServiceException::notFound('This video has no sale policy; configure it first');
        }
        $now = $this->clock->now();
        $expires = $days === null ? null : SystemClock::sql($now->modify('+' . $days . ' days'));
        return $this->db->transaction(function () use ($admin, $usersId, $videosId, $now, $expires, $reason) {
            $id = $this->db->insert(
                "INSERT INTO mh_entitlements (users_id, videos_id, source_type, order_item_id, granted_at, expires_at, status, created_by) VALUES (?, ?, 'ADMIN_GRANT', NULL, ?, ?, 'ACTIVE', ?)",
                [$usersId, $videosId, SystemClock::sql($now), $expires, $admin->usersId]
            );
            $this->audit->record($admin, 'ENTITLEMENT_GRANTED', 'entitlement', $id, ['users_id' => $usersId, 'videos_id' => $videosId, 'expires_at' => $expires, 'reason' => $reason]);
            return $id;
        });
    }

    public function revoke(Actor $admin, int $entitlementId, string $reason): void
    {
        if (!$admin->isAdmin()) {
            throw ServiceException::forbidden();
        }
        $reason = Validator::text($reason, 2, 40, 'reason');
        $this->db->transaction(function () use ($admin, $entitlementId, $reason) {
            $row = $this->db->row('SELECT * FROM mh_entitlements WHERE id = ? FOR UPDATE', [$entitlementId]);
            if ($row === null) {
                throw ServiceException::notFound('Entitlement not found');
            }
            if ($row['status'] === 'REVOKED') {
                throw ServiceException::state('Already revoked');
            }
            $this->db->exec("UPDATE mh_entitlements SET status = 'REVOKED', revoked_at = ?, revoke_reason = ? WHERE id = ?", [SystemClock::sql($this->clock->now()), $reason, $entitlementId]);
            $this->audit->record($admin, 'ENTITLEMENT_REVOKED', 'entitlement', $entitlementId, ['users_id' => (int) $row['users_id'], 'videos_id' => (int) $row['videos_id'], 'reason' => $reason]);
        });
    }

    /** Refund path: revoke everything granted by the items of an order. @return int number of revoked entitlements */
    public function revokeForOrder(int $orderId, string $reason, \DateTimeImmutable $at): int
    {
        return $this->db->exec(
            "UPDATE mh_entitlements SET status = 'REVOKED', revoked_at = ?, revoke_reason = ?
             WHERE status = 'ACTIVE' AND order_item_id IN (SELECT id FROM mh_order_items WHERE order_id = ?)",
            [SystemClock::sql($at), substr($reason, 0, 40), $orderId]
        );
    }

    // ----------------------------------------------------------------------------- queries ----

    /**
     * Videos a member can currently watch because of purchases or grants (portal "My purchases").
     * @return array<int,array<string,mixed>>
     */
    public function activeForUser(int $usersId, ?\DateTimeImmutable $now = null): array
    {
        $nowSql = SystemClock::sql($now ?? $this->clock->now());
        $rows = $this->db->all(
            "SELECT e.id, e.videos_id, e.source_type, e.granted_at, e.expires_at FROM mh_entitlements e
             WHERE e.users_id = ? AND e.status = 'ACTIVE' AND (e.expires_at IS NULL OR e.expires_at > ?) ORDER BY e.id DESC",
            [$usersId, $nowSql]
        );
        $videos = $this->gateway->videosByIds(array_map('intval', array_column($rows, 'videos_id')));
        foreach ($rows as &$r) {
            $r['video'] = $videos[(int) $r['videos_id']] ?? null;
        }
        unset($r);
        return $rows;
    }

    /** @return array<int,array<string,mixed>> every entitlement row of a user, newest first (admin member page) */
    public function allForUser(int $usersId): array
    {
        return $this->db->all('SELECT * FROM mh_entitlements WHERE users_id = ? ORDER BY id DESC LIMIT 500', [$usersId]);
    }
}
