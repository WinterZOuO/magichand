<?php

namespace MagicBusiness\Services;

/** Typed access to mh_settings. Only known keys can be written, each with its own validation. */
final class Settings
{
    public const CURRENCY = 'currency.default';
    public const HOLD_DAYS = 'ledger.hold_days';
    public const PAYOUT_MIN = 'payout.min_minor';
    public const PAYOUT_MAX_OPEN = 'payout.max_open';
    public const ORDER_TTL = 'order.pending_ttl_minutes';
    public const REFERRAL_COMMISSION = 'referral.commission_enabled';

    /** key => [default, min, max] (ints) or [default, allowed values] */
    private const DEFINITIONS = [
        self::CURRENCY => ['HKD'],
        self::HOLD_DAYS => ['7', 0, 365],
        self::PAYOUT_MIN => ['5000', 0, 1000000000],
        self::PAYOUT_MAX_OPEN => ['3', 1, 20],
        self::ORDER_TTL => ['1440', 5, 43200],
        self::REFERRAL_COMMISSION => ['0', ['0', '1']],
    ];

    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var array<string,string>|null */
    private $cache = null;

    public function __construct(Db $db, Clock $clock)
    {
        $this->db = $db;
        $this->clock = $clock;
    }

    public function keys(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    public function get(string $key): string
    {
        if (!isset(self::DEFINITIONS[$key])) {
            throw new \InvalidArgumentException('unknown setting');
        }
        if ($this->cache === null) {
            $this->cache = [];
            foreach ($this->db->all('SELECT setting_key, setting_value FROM mh_settings') as $row) {
                $this->cache[$row['setting_key']] = (string) $row['setting_value'];
            }
        }
        return $this->cache[$key] ?? (string) self::DEFINITIONS[$key][0];
    }

    public function getInt(string $key): int
    {
        return (int) $this->get($key);
    }

    /** @return array<string,string> */
    public function all(): array
    {
        $out = [];
        foreach ($this->keys() as $k) {
            $out[$k] = $this->get($k);
        }
        return $out;
    }

    public function set(string $key, $value, Actor $actor, AuditLog $audit): void
    {
        if (!isset(self::DEFINITIONS[$key])) {
            throw ServiceException::validation('Unknown setting');
        }
        if (!$actor->isAdmin()) {
            throw ServiceException::forbidden();
        }
        $def = self::DEFINITIONS[$key];
        $value = is_string($value) ? trim($value) : (string) $value;
        if ($key === self::CURRENCY) {
            $value = Validator::currency($value);
        } elseif (isset($def[2])) {
            $value = (string) Validator::intRange($value, (int) $def[1], (int) $def[2], $key);
        } else {
            $value = Validator::enum($value, $def[1], $key);
        }
        $old = $this->get($key);
        $now = SystemClock::sql($this->clock->now());
        $this->db->exec(
            'INSERT INTO mh_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
            [$key, $value, $actor->usersId, $now]
        );
        $this->cache = null;
        $audit->record($actor, 'SETTING_CHANGED', 'setting', $key, ['old' => $old, 'new' => $value]);
    }
}
