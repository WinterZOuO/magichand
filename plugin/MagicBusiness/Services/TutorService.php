<?php

namespace MagicBusiness\Services;

/**
 * Tutor lifecycle: member application or admin creation, approval, rejection, suspension, profile edits.
 * The profile status (workflow) and the TUTOR role row (authorization) change in ONE transaction.
 *   APPLIED -> APPROVED | REJECTED     APPROVED <-> SUSPENDED     REJECTED -> APPLIED (re-application)
 */
final class TutorService
{
    private const TRANSITIONS = [
        'APPLIED' => ['APPROVED', 'REJECTED'],
        'APPROVED' => ['SUSPENDED'],
        'SUSPENDED' => ['APPROVED'],
    ];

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

    /** A member applies to become a tutor (acts for themselves only). */
    public function apply(Actor $actor, string $displayName, ?string $bio, ?string $payoutInstructions): array
    {
        $usersId = $actor->usersId;
        if ($usersId <= 0) {
            throw ServiceException::forbidden();
        }
        [$name, $bio, $instr] = $this->cleanProfile($displayName, $bio, $payoutInstructions);
        if ($this->gateway->user($usersId) === null) {
            throw ServiceException::notFound('User not found');
        }
        $now = SystemClock::sql($this->clock->now());
        return $this->db->transaction(function () use ($usersId, $name, $bio, $instr, $now, $actor) {
            $row = $this->db->row('SELECT * FROM mh_tutor_profiles WHERE users_id = ? FOR UPDATE', [$usersId]);
            if ($row !== null && $row['status'] !== 'REJECTED') {
                throw ServiceException::conflict('An application or tutor profile already exists');
            }
            if ($row === null) {
                $this->db->insert(
                    "INSERT INTO mh_tutor_profiles (users_id, display_name, bio, payout_instructions, status, applied_at, created_at, updated_at) VALUES (?, ?, ?, ?, 'APPLIED', ?, ?, ?)",
                    [$usersId, $name, $bio, $instr, $now, $now, $now]
                );
            } else {
                $this->db->exec(
                    "UPDATE mh_tutor_profiles SET display_name = ?, bio = ?, payout_instructions = ?, status = 'APPLIED', applied_at = ?, reviewed_at = NULL, reviewed_by = NULL, review_note = NULL, updated_at = ? WHERE users_id = ?",
                    [$name, $bio, $instr, $now, $now, $usersId]
                );
            }
            $this->roles->ensureMember($usersId);
            $this->audit->record($actor, 'TUTOR_APPLIED', 'tutor', $usersId, ['display_name' => $name]);
            return $this->profile($usersId);
        });
    }

    /** Admin creates (or directly approves) a tutor for an existing AVideo user. */
    public function adminCreate(Actor $admin, int $usersId, string $displayName, ?string $bio = null, ?string $payoutInstructions = null): array
    {
        $this->requireAdmin($admin);
        $usersId = Validator::id($usersId, 'user');
        [$name, $bio, $instr] = $this->cleanProfile($displayName, $bio, $payoutInstructions);
        if ($this->gateway->user($usersId) === null) {
            throw ServiceException::notFound('User not found');
        }
        $now = SystemClock::sql($this->clock->now());
        return $this->db->transaction(function () use ($admin, $usersId, $name, $bio, $instr, $now) {
            $row = $this->db->row('SELECT * FROM mh_tutor_profiles WHERE users_id = ? FOR UPDATE', [$usersId]);
            if ($row !== null && in_array($row['status'], ['APPROVED', 'SUSPENDED'], true)) {
                throw ServiceException::conflict('This user is already a tutor');
            }
            if ($row === null) {
                $this->db->insert(
                    "INSERT INTO mh_tutor_profiles (users_id, display_name, bio, payout_instructions, status, applied_at, reviewed_at, reviewed_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'APPROVED', ?, ?, ?, ?, ?)",
                    [$usersId, $name, $bio, $instr, $now, $now, $admin->usersId, $now, $now]
                );
            } else {
                $this->db->exec(
                    "UPDATE mh_tutor_profiles SET display_name = ?, bio = COALESCE(?, bio), payout_instructions = COALESCE(?, payout_instructions), status = 'APPROVED', reviewed_at = ?, reviewed_by = ?, review_note = NULL, updated_at = ? WHERE users_id = ?",
                    [$name, $bio, $instr, $now, $admin->usersId, $now, $usersId]
                );
            }
            $this->roles->ensureMember($usersId);
            $this->roles->setTutorRole($usersId, 'ACTIVE', $admin);
            $this->audit->record($admin, 'TUTOR_CREATED', 'tutor', $usersId, ['display_name' => $name]);
            return $this->profile($usersId);
        });
    }

    public function approve(Actor $admin, int $usersId, ?string $note = null): array
    {
        return $this->transition($admin, $usersId, 'APPROVED', $note, 'TUTOR_APPROVED');
    }

    public function reject(Actor $admin, int $usersId, ?string $note = null): array
    {
        return $this->transition($admin, $usersId, 'REJECTED', $note, 'TUTOR_REJECTED');
    }

    public function suspend(Actor $admin, int $usersId, ?string $note = null): array
    {
        return $this->transition($admin, $usersId, 'SUSPENDED', $note, 'TUTOR_SUSPENDED');
    }

    public function reactivate(Actor $admin, int $usersId, ?string $note = null): array
    {
        return $this->transition($admin, $usersId, 'APPROVED', $note, 'TUTOR_REACTIVATED');
    }

    /** A tutor edits their own profile (admins may edit any). Suspended tutors cannot. */
    public function updateProfile(Actor $actor, int $usersId, string $displayName, ?string $bio, ?string $payoutInstructions): array
    {
        [$name, $bio, $instr] = $this->cleanProfile($displayName, $bio, $payoutInstructions);
        $now = SystemClock::sql($this->clock->now());
        return $this->db->transaction(function () use ($actor, $usersId, $name, $bio, $instr, $now) {
            $row = $this->db->row('SELECT * FROM mh_tutor_profiles WHERE users_id = ? FOR UPDATE', [$usersId]);
            if ($row === null) {
                throw ServiceException::notFound('Tutor not found');
            }
            $own = $actor->usersId === $usersId && $row['status'] === 'APPROVED';
            if (!$own && !$actor->isAdmin()) {
                throw ServiceException::forbidden();
            }
            $this->db->exec(
                'UPDATE mh_tutor_profiles SET display_name = ?, bio = ?, payout_instructions = ?, updated_at = ? WHERE users_id = ?',
                [$name, $bio, $instr, $now, $usersId]
            );
            $this->audit->record($actor, 'TUTOR_PROFILE_UPDATED', 'tutor', $usersId, ['display_name' => $name, 'instructions_changed' => ($row['payout_instructions'] ?? null) !== $instr]);
            return $this->profile($usersId);
        });
    }

    public function profile(int $usersId): ?array
    {
        return $this->db->row('SELECT * FROM mh_tutor_profiles WHERE users_id = ?', [$usersId]);
    }

    /** @return array<int,array<string,mixed>> */
    public function listTutors(?string $status = null, ?string $query = null, int $limit = 100, int $offset = 0): array
    {
        $where = [];
        $params = [];
        if ($status !== null && $status !== '') {
            $where[] = 'status = ?';
            $params[] = Validator::enum($status, ['APPLIED', 'APPROVED', 'REJECTED', 'SUSPENDED'], 'status');
        }
        if ($query !== null && trim($query) !== '') {
            $where[] = '(display_name LIKE ? OR users_id = ?)';
            $params[] = '%' . addcslashes(trim($query), '%_\\') . '%';
            $params[] = ctype_digit(trim($query)) ? (int) trim($query) : 0;
        }
        $params[] = max(1, min(500, $limit));
        $params[] = max(0, $offset);
        return $this->db->all('SELECT * FROM mh_tutor_profiles' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT ? OFFSET ?', $params);
    }

    /** @return array<string,int> status => count */
    public function countByStatus(): array
    {
        $out = ['APPLIED' => 0, 'APPROVED' => 0, 'REJECTED' => 0, 'SUSPENDED' => 0];
        foreach ($this->db->all('SELECT status, COUNT(*) AS n FROM mh_tutor_profiles GROUP BY status') as $r) {
            $out[$r['status']] = (int) $r['n'];
        }
        return $out;
    }

    private function transition(Actor $admin, int $usersId, string $to, ?string $note, string $auditAction): array
    {
        $this->requireAdmin($admin);
        $usersId = Validator::id($usersId, 'tutor');
        $note = Validator::optionalText($note, 255, 'note');
        $now = SystemClock::sql($this->clock->now());
        return $this->db->transaction(function () use ($admin, $usersId, $to, $note, $now, $auditAction) {
            $row = $this->db->row('SELECT * FROM mh_tutor_profiles WHERE users_id = ? FOR UPDATE', [$usersId]);
            if ($row === null) {
                throw ServiceException::notFound('Tutor not found');
            }
            $from = (string) $row['status'];
            if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                throw ServiceException::state("A tutor in status $from cannot become $to");
            }
            $this->db->exec(
                'UPDATE mh_tutor_profiles SET status = ?, reviewed_at = ?, reviewed_by = ?, review_note = ?, updated_at = ? WHERE users_id = ?',
                [$to, $now, $admin->usersId, $note, $now, $usersId]
            );
            if ($to === 'APPROVED') {
                $this->roles->ensureMember($usersId);
                $this->roles->setTutorRole($usersId, 'ACTIVE', $admin);
            } elseif ($to === 'SUSPENDED') {
                $this->roles->setTutorRole($usersId, 'SUSPENDED', $admin);
            }
            $this->audit->record($admin, $auditAction, 'tutor', $usersId, ['from' => $from, 'to' => $to, 'note' => $note]);
            return $this->profile($usersId);
        });
    }

    /** @return array{0:string,1:?string,2:?string} */
    private function cleanProfile(string $displayName, ?string $bio, ?string $instructions): array
    {
        return [
            Validator::text($displayName, 2, 80, 'display name'),
            Validator::optionalText($bio, 4000, 'bio'),
            Validator::optionalText($instructions, 2000, 'payout instructions'),
        ];
    }

    private function requireAdmin(Actor $actor): void
    {
        if (!$actor->isAdmin()) {
            throw ServiceException::forbidden();
        }
    }
}
