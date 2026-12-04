<?php

namespace MagicBusiness\Services;

/**
 * Business roles on top of AVideo's identity (users.id is canonical). Roles live in mh_user_roles; the AVideo
 * administrator flag is always honoured. Every authorization decision in the plugin starts here, server-side.
 */
final class RoleService
{
    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var AvideoGateway */
    private $gateway;
    /** @var AuditLog */
    private $audit;

    public function __construct(Db $db, Clock $clock, AvideoGateway $gateway, AuditLog $audit)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->gateway = $gateway;
        $this->audit = $audit;
    }

    public function resolve(int $usersId): Roles
    {
        if ($usersId <= 0) {
            return new Roles(0, false, null);
        }
        $adminRow = false;
        $tutor = null;
        foreach ($this->db->all('SELECT role, status FROM mh_user_roles WHERE users_id = ?', [$usersId]) as $r) {
            if ($r['role'] === 'ADMIN' && $r['status'] === 'ACTIVE') {
                $adminRow = true;
            }
            if ($r['role'] === 'TUTOR') {
                $tutor = (string) $r['status'];
            }
        }
        return new Roles($usersId, $adminRow || $this->gateway->isCoreAdmin($usersId), $tutor);
    }

    /** Every AVideo account is a member: create the MEMBER row (idempotent). Returns false when the user does not exist. */
    public function ensureMember(int $usersId): bool
    {
        if ($this->gateway->user($usersId) === null) {
            return false;
        }
        $now = SystemClock::sql($this->clock->now());
        $this->db->exec(
            "INSERT INTO mh_user_roles (users_id, role, status, granted_by, created_at, updated_at) VALUES (?, 'MEMBER', 'ACTIVE', NULL, ?, ?)
             ON DUPLICATE KEY UPDATE users_id = users_id",
            [$usersId, $now, $now]
        );
        return true;
    }

    /** Create or change the TUTOR role row (called by TutorService inside its transaction). */
    public function setTutorRole(int $usersId, string $status, Actor $by): void
    {
        $status = Validator::enum($status, ['ACTIVE', 'SUSPENDED'], 'role status');
        $now = SystemClock::sql($this->clock->now());
        $this->db->exec(
            "INSERT INTO mh_user_roles (users_id, role, status, granted_by, created_at, updated_at) VALUES (?, 'TUTOR', ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status), granted_by = VALUES(granted_by), updated_at = VALUES(updated_at)",
            [$usersId, $status, $by->usersId > 0 ? $by->usersId : null, $now, $now]
        );
    }

    /** The ADMIN business role can only be granted by an AVideo administrator (core flag), never by a MagicHand admin alone. */
    public function grantAdmin(int $usersId, Actor $by): void
    {
        $this->requireCoreAdmin($by);
        if ($this->gateway->user($usersId) === null) {
            throw ServiceException::notFound('User not found');
        }
        $now = SystemClock::sql($this->clock->now());
        $this->db->transaction(function () use ($usersId, $by, $now) {
            $this->db->exec(
                "INSERT INTO mh_user_roles (users_id, role, status, granted_by, created_at, updated_at) VALUES (?, 'ADMIN', 'ACTIVE', ?, ?, ?)
                 ON DUPLICATE KEY UPDATE status = 'ACTIVE', granted_by = VALUES(granted_by), updated_at = VALUES(updated_at)",
                [$usersId, $by->usersId, $now, $now]
            );
            $this->audit->record($by, 'ROLE_ADMIN_GRANTED', 'user', $usersId);
        });
    }

    public function revokeAdmin(int $usersId, Actor $by): void
    {
        $this->requireCoreAdmin($by);
        $now = SystemClock::sql($this->clock->now());
        $this->db->transaction(function () use ($usersId, $by, $now) {
            $this->db->exec("UPDATE mh_user_roles SET status = 'SUSPENDED', updated_at = ? WHERE users_id = ? AND role = 'ADMIN'", [$now, $usersId]);
            $this->audit->record($by, 'ROLE_ADMIN_REVOKED', 'user', $usersId);
        });
    }

    /** @return int[] users with an active ADMIN role row */
    public function adminRoleHolders(): array
    {
        return array_map('intval', array_column($this->db->all("SELECT users_id FROM mh_user_roles WHERE role = 'ADMIN' AND status = 'ACTIVE'"), 'users_id'));
    }

    /**
     * Mapping for AVideo's userCanUpload hook: +1 active tutor, -1 suspended tutor, 0 no opinion.
     */
    public function uploadVote(int $usersId): int
    {
        $status = $this->resolve($usersId)->tutorStatus;
        return $status === 'ACTIVE' ? 1 : ($status === 'SUSPENDED' ? -1 : 0);
    }

    private function requireCoreAdmin(Actor $by): void
    {
        if (!$by->isAdmin() || !$this->gateway->isCoreAdmin($by->usersId)) {
            throw ServiceException::forbidden('Only an AVideo administrator can change administrator roles');
        }
    }
}
