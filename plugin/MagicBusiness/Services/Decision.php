<?php

namespace MagicBusiness\Services;

/** Outcome of an access check: allowed or denied, why (stable reason code), and when the access ends (if it does). */
final class Decision
{
    // Allow reasons
    public const OWNER = 'OWNER';
    public const ADMIN = 'ADMIN';
    public const FREE = 'FREE';
    public const PURCHASE_PERMANENT = 'PURCHASE_PERMANENT';
    public const PURCHASE_TIMED = 'PURCHASE_TIMED';
    public const MEMBERSHIP = 'MEMBERSHIP';
    public const ADMIN_GRANT = 'ADMIN_GRANT';
    // Deny reasons
    public const ANONYMOUS = 'ANONYMOUS';
    public const NO_PRODUCT = 'NO_PRODUCT';
    public const NOT_PUBLISHED = 'NOT_PUBLISHED';
    public const NO_ENTITLEMENT = 'NO_ENTITLEMENT';
    public const EXPIRED = 'EXPIRED';
    public const REVOKED = 'REVOKED';
    public const ERROR = 'ERROR';

    /** @var bool */
    public $allowed;
    /** @var string */
    public $reason;
    /** @var \DateTimeImmutable|null null = does not expire (or denied) */
    public $expiresAt;

    private function __construct(bool $allowed, string $reason, ?\DateTimeImmutable $expiresAt)
    {
        $this->allowed = $allowed;
        $this->reason = $reason;
        $this->expiresAt = $expiresAt;
    }

    public static function allow(string $reason, ?\DateTimeImmutable $expiresAt = null): self
    {
        return new self(true, $reason, $expiresAt);
    }

    public static function deny(string $reason): self
    {
        return new self(false, $reason, null);
    }

    public function toArray(): array
    {
        return [
            'allowed' => $this->allowed,
            'reason' => $this->reason,
            'expiresAt' => $this->expiresAt ? $this->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') : null,
        ];
    }
}
