<?php

namespace MagicBusiness\Services;

/** Resolved business roles of one user (value object built by RoleService::resolve on the server). */
final class Roles
{
    /** @var int */
    public $usersId;
    /** @var bool core administrator or MagicHand ADMIN role */
    public $isAdmin;
    /** @var string|null null, 'ACTIVE' or 'SUSPENDED' (TUTOR role status) */
    public $tutorStatus;

    public function __construct(int $usersId, bool $isAdmin, ?string $tutorStatus)
    {
        $this->usersId = $usersId;
        $this->isAdmin = $isAdmin;
        $this->tutorStatus = $tutorStatus;
    }

    public function isSignedIn(): bool
    {
        return $this->usersId > 0;
    }

    public function isActiveTutor(): bool
    {
        return $this->tutorStatus === 'ACTIVE';
    }

    public function isSuspendedTutor(): bool
    {
        return $this->tutorStatus === 'SUSPENDED';
    }

    /** The audit/authorization identity for this user (highest role wins). */
    public function actor(?string $ip = null): Actor
    {
        $role = $this->isAdmin ? Actor::ADMIN : ($this->isActiveTutor() ? Actor::TUTOR : Actor::MEMBER);
        return new Actor($this->usersId, $role, $ip);
    }
}
