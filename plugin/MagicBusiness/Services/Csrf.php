<?php

namespace MagicBusiness\Services;

/**
 * Session- and user-bound CSRF token for MagicBusiness state-changing endpoints.
 *
 * Why not AVideo's globalToken? AVideo renders a valid globalToken into the head of EVERY page,
 * including for anonymous visitors (view/include/head.php), and isGlobalTokenValid() only checks
 * that it decrypts and has not expired - it is not bound to a session or user (the core's own
 * security notes in objects/functions.php describe this as by design). It is therefore not a
 * CSRF defence. This token is HMAC(secret, userId | sha256(sessionId) | expiry): useless to
 * anyone who is not the logged-in owner of that session.
 *
 * Pure functions (no AVideo dependency) so they are unit-tested.
 */
final class Csrf
{
    /**
     * Purpose-specific key derived from the site secret (AVideo's salt), so the raw salt is never used directly as the HMAC key
     * of this feature. An empty site secret gives an empty key, which verify() refuses (fail closed).
     */
    public static function keyFor(string $siteSecret): string
    {
        return $siteSecret === '' ? '' : hash_hmac('sha256', 'magicbusiness-csrf-v1', $siteSecret);
    }

    public static function issue(int $usersId, string $sessionId, string $secret, int $ttl = 3600, ?int $now = null): string
    {
        $exp = ($now ?? time()) + $ttl;
        $payload = $usersId . '.' . substr(hash('sha256', $sessionId), 0, 24) . '.' . $exp;
        return self::b64($payload) . '.' . hash_hmac('sha256', $payload, $secret);
    }

    public static function verify(string $token, int $usersId, string $sessionId, string $secret, ?int $now = null): bool
    {
        if ($usersId <= 0 || $sessionId === '' || $secret === '' || substr_count($token, '.') !== 1) {
            return false;
        }
        [$encoded, $mac] = explode('.', $token, 2);
        $payload = self::unb64($encoded);
        if ($payload === null || !hash_equals(hash_hmac('sha256', $payload, $secret), $mac)) {
            return false;
        }
        $parts = explode('.', $payload);
        if (count($parts) !== 3) {
            return false;
        }
        [$uid, $sess, $exp] = $parts;
        return (int) $uid === $usersId
            && hash_equals(substr(hash('sha256', $sessionId), 0, 24), $sess)
            && (int) $exp >= ($now ?? time());
    }

    /**
     * Same-origin check for browsers that send Origin (all of them on POST). A missing Origin
     * (non-browser client) is rejected for state-changing requests: the admin page always sends it.
     */
    public static function originMatches(?string $origin, string $siteRootUrl): bool
    {
        if ($origin === null || $origin === '') {
            return false;
        }
        $o = parse_url($origin);
        $s = parse_url($siteRootUrl);
        if (!$o || !$s || empty($o['host']) || empty($s['host'])) {
            return false;
        }
        $port = static function (array $p): int {
            return (int) ($p['port'] ?? (($p['scheme'] ?? 'http') === 'https' ? 443 : 80));
        };
        return strtolower($o['scheme'] ?? '') === strtolower($s['scheme'] ?? '')
            && strtolower($o['host']) === strtolower($s['host'])
            && $port($o) === $port($s);
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function unb64(string $s): ?string
    {
        $decoded = base64_decode(strtr($s, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }
}
