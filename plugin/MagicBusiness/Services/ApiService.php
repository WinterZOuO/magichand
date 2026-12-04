<?php

namespace MagicBusiness\Services;

/**
 * Logic behind the AVideo API plugin routes (plugin/API/get.json.php?APIPlugin=MagicBusiness&APIName=...). MagicBusiness.php
 * only adapts the call; the caller is always an Actor built from the database-resolved roles of the session user.
 */
final class ApiService
{
    /** @var EntitlementService */
    private $entitlements;
    /** @var Reconciliation */
    private $reconciliation;
    /** @var RateLimiter */
    private $limiter;

    public function __construct(EntitlementService $entitlements, Reconciliation $reconciliation, RateLimiter $limiter)
    {
        $this->entitlements = $entitlements;
        $this->reconciliation = $reconciliation;
        $this->limiter = $limiter;
    }

    /**
     * Access decision for one video. Members ask about themselves; administrators may ask about any user.
     * @param mixed $videosId
     * @param mixed $usersId
     * @return array{videos_id:int,users_id:int,allowed:bool,reason:string,expiresAt:?string}
     */
    public function entitlement(Actor $viewer, $videosId, $usersId = null): array
    {
        if ($viewer->usersId <= 0) {
            throw ServiceException::forbidden('Sign in first');
        }
        $this->limiter->hit('api-entitlement:' . $viewer->usersId, 120, 60);
        $video = Validator::id($videosId, 'video');
        $target = $viewer->usersId;
        if ($usersId !== null && $usersId !== '' && (int) $usersId !== $viewer->usersId) {
            if (!$viewer->isAdmin()) {
                throw ServiceException::forbidden();
            }
            $target = Validator::id($usersId, 'user');
        }
        return ['videos_id' => $video, 'users_id' => $target] + $this->entitlements->decide($target, $video)->toArray();
    }

    /**
     * Run the consistency checks of the ledger (administrators only).
     * @return array<string,mixed>
     */
    public function reconciliation(Actor $viewer): array
    {
        if (!$viewer->isAdmin()) {
            throw ServiceException::forbidden();
        }
        return $this->reconciliation->run();
    }
}
