<?php

namespace MagicBusiness\Services;

/**
 * Commission rules (platform default + per-tutor overrides, append-only history) and the per-sale snapshot.
 * Changing a rate only adds a rule row; every sale keeps the rate it was settled with (mh_commissions).
 */
final class CommissionService
{
    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var Settings */
    private $settings;
    /** @var AuditLog */
    private $audit;

    public function __construct(Db $db, Clock $clock, Settings $settings, AuditLog $audit)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->settings = $settings;
        $this->audit = $audit;
    }

    /**
     * The rule in force at $at for a tutor: latest tutor override with a rate, else the latest default.
     * @return array{id:int,bps:int,source:string}
     */
    public function ruleFor(?int $tutorUsersId, \DateTimeImmutable $at): array
    {
        $atSql = SystemClock::sql($at);
        if ($tutorUsersId !== null && $tutorUsersId > 0) {
            $r = $this->db->row(
                "SELECT id, platform_bps FROM mh_commission_rules WHERE scope = 'TUTOR' AND tutor_users_id = ? AND effective_from <= ?
                 ORDER BY effective_from DESC, id DESC LIMIT 1",
                [$tutorUsersId, $atSql]
            );
            if ($r !== null && $r['platform_bps'] !== null) {
                return ['id' => (int) $r['id'], 'bps' => (int) $r['platform_bps'], 'source' => 'TUTOR_OVERRIDE'];
            }
        }
        $d = $this->db->row(
            "SELECT id, platform_bps FROM mh_commission_rules WHERE scope = 'DEFAULT' AND effective_from <= ? ORDER BY effective_from DESC, id DESC LIMIT 1",
            [$atSql]
        );
        if ($d === null) {
            throw new \RuntimeException('No default commission rule is configured');
        }
        return ['id' => (int) $d['id'], 'bps' => (int) $d['platform_bps'], 'source' => 'DEFAULT'];
    }

    public function setDefault(int $platformBps, ?string $note, Actor $admin): int
    {
        $this->requireAdmin($admin);
        $bps = Validator::intRange($platformBps, 0, 10000, 'platform share');
        $note = Validator::optionalText($note, 255, 'note');
        $id = $this->db->insert(
            "INSERT INTO mh_commission_rules (scope, tutor_users_id, platform_bps, effective_from, note, created_by, created_at) VALUES ('DEFAULT', 0, ?, ?, ?, ?, ?)",
            [$bps, $now = SystemClock::sql($this->clock->now()), $note, $admin->usersId, $now]
        );
        $this->audit->record($admin, 'COMMISSION_DEFAULT_SET', 'commission_rule', $id, ['platform_bps' => $bps]);
        return $id;
    }

    /** @param int|null $platformBps null removes the override (the default applies again) */
    public function setTutorOverride(int $tutorUsersId, ?int $platformBps, ?string $note, Actor $admin): int
    {
        $this->requireAdmin($admin);
        $tutorUsersId = Validator::id($tutorUsersId, 'tutor');
        if (!$this->db->row('SELECT id FROM mh_tutor_profiles WHERE users_id = ?', [$tutorUsersId])) {
            throw ServiceException::notFound('Tutor not found');
        }
        $bps = $platformBps === null ? null : Validator::intRange($platformBps, 0, 10000, 'platform share');
        $note = Validator::optionalText($note, 255, 'note');
        $id = $this->db->insert(
            "INSERT INTO mh_commission_rules (scope, tutor_users_id, platform_bps, effective_from, note, created_by, created_at) VALUES ('TUTOR', ?, ?, ?, ?, ?, ?)",
            [$tutorUsersId, $bps, $now = SystemClock::sql($this->clock->now()), $note, $admin->usersId, $now]
        );
        $this->audit->record($admin, 'COMMISSION_TUTOR_SET', 'commission_rule', $id, ['tutor' => $tutorUsersId, 'platform_bps' => $bps]);
        return $id;
    }

    /** @return array<int,array<string,mixed>> newest first; all rules, or the rules of one tutor plus defaults */
    public function history(?int $tutorUsersId = null): array
    {
        if ($tutorUsersId === null) {
            return $this->db->all('SELECT * FROM mh_commission_rules ORDER BY id DESC LIMIT 500');
        }
        return $this->db->all(
            "SELECT * FROM mh_commission_rules WHERE scope = 'DEFAULT' OR tutor_users_id = ? ORDER BY id DESC LIMIT 500",
            [$tutorUsersId]
        );
    }

    /**
     * Snapshot the split of one paid order item (called inside the settlement transaction, once per item:
     * UNIQUE(order_item_id) makes a second allocation impossible).
     * @param array<string,mixed> $item  row of mh_order_items
     * @return array<string,mixed> the stored mh_commissions row
     */
    public function allocate(array $item, int $orderId, \DateTimeImmutable $paidAt): array
    {
        $gross = (int) $item['final_minor'];
        $tutor = (int) ($item['tutor_users_id'] ?? 0);
        if ($tutor > 0) {
            $rule = $this->ruleFor($tutor, $paidAt);
            [$platform, $tutorShare] = Money::split($gross, $rule['bps']);
        } else {
            $rule = ['id' => null, 'bps' => 10000, 'source' => 'PLATFORM_ONLY'];
            [$platform, $tutorShare] = [$gross, 0];
        }
        $hold = $this->settings->getInt(Settings::HOLD_DAYS);
        $paidSql = SystemClock::sql($paidAt);
        $available = SystemClock::sql($paidAt->modify('+' . $hold . ' days'));
        $status = $tutorShare === 0 ? 'AVAILABLE' : 'PENDING';
        try {
            $id = $this->db->insert(
                'INSERT INTO mh_commissions (order_item_id, order_id, tutor_users_id, currency, gross_minor, platform_bps, platform_minor, tutor_minor,
                   rule_id, rule_source, status, hold_days, available_at, matured_at, reversed_at, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?)',
                [(int) $item['id'], $orderId, $tutor, (string) $item['currency'], $gross, $rule['bps'], $platform, $tutorShare,
                    $rule['id'], $rule['source'], $status, $hold, $available, $status === 'AVAILABLE' ? $paidSql : null, $paidSql]
            );
        } catch (DbException $e) {
            if ($e->isDuplicateKey()) {
                throw ServiceException::conflict('Commission already allocated for this order item');
            }
            throw $e;
        }
        return $this->db->row('SELECT * FROM mh_commissions WHERE id = ?', [$id]);
    }

    private function requireAdmin(Actor $actor): void
    {
        if (!$actor->isAdmin()) {
            throw ServiceException::forbidden();
        }
    }
}
