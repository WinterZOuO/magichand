<?php

namespace MagicBusiness\Controllers;

use MagicBusiness\Services\Container;
use MagicBusiness\Services\Logger;
use MagicBusiness\Services\ReferralService;

/**
 * Referral link: plugin/MagicBusiness/Controllers/ref.php?code=ABCD2345 (called by ref.php).
 * Remembers the code in a cookie for 30 days and sends the visitor to AVideo's sign-up page; the code is applied when the
 * account is created (Hooks::signedUp). An unknown or malformed code is ignored: the visitor still reaches the sign-up page
 * and no cookie is set. The endpoint never reveals who owns a code.
 */
final class RefController
{
    public const COOKIE = 'mh_ref';
    public const COOKIE_DAYS = 30;

    /**
     * @param mixed $codeInput raw query value
     * @return array{location:string,cookie:array{name:string,value:string,expires:int}|null}
     */
    public static function handle(Container $c, $codeInput, string $ip, string $siteRootUrl, int $now): array
    {
        $location = rtrim($siteRootUrl, '/') . '/signUp';
        $code = ReferralService::normalize($codeInput);
        if ($code === null) {
            return ['location' => $location, 'cookie' => null];
        }
        try {
            $c->rateLimiter()->hit('ref:' . $ip, 60, 60);
            if ($c->referrals()->ownerOf($code) === null) {
                return ['location' => $location, 'cookie' => null];
            }
        } catch (\Throwable $e) {
            // Rate limited or the database is unavailable: skip the cookie, keep the visitor moving.
            if (!$e instanceof \MagicBusiness\Services\ServiceException) {
                Logger::error('referral link failed', ['exception' => get_class($e), 'message' => $e->getMessage()]);
            }
            return ['location' => $location, 'cookie' => null];
        }
        return ['location' => $location, 'cookie' => ['name' => self::COOKIE, 'value' => $code, 'expires' => $now + self::COOKIE_DAYS * 86400]];
    }
}
