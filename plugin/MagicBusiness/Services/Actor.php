<?php

namespace MagicBusiness\Services;

/** Who performs an operation: recorded in the audit log and used by authorization checks in services. */
final class Actor
{
    public const SYSTEM = 'SYSTEM';
    public const PROVIDER = 'PROVIDER';
    public const ADMIN = 'ADMIN';
    public const TUTOR = 'TUTOR';
    public const MEMBER = 'MEMBER';

    /** @var int */
    public $usersId;
    /** @var string */
    public $role;
    /** @var string|null */
    public $ip;

    public function __construct(int $usersId, string $role, ?string $ip = null)
    {
        $this->usersId = $usersId;
        $this->role = $role;
        $this->ip = $ip;
    }

    public static function system(): self
    {
        return new self(0, self::SYSTEM);
    }

    public static function provider(?string $ip = null): self
    {
        return new self(0, self::PROVIDER, $ip);
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ADMIN;
    }
}
