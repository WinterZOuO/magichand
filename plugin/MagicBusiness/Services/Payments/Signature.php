<?php

namespace MagicBusiness\Services\Payments;

use MagicBusiness\Services\ServiceException;

/**
 * Webhook authentication: "t=<unix time>,v1=<hex HMAC-SHA256(secret, t . '.' . raw body)>" (the scheme documented by
 * Stripe, implemented here from that description; the simulator uses the same scheme). The signature covers the exact
 * bytes received, the timestamp bounds replay of captured deliveries, comparison is constant-time, and several v1
 * values are accepted (secret rotation).
 */
final class Signature
{
    public const TOLERANCE_SECONDS = 300;

    public static function header(string $secret, string $rawBody, int $timestamp): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    }

    /** @throws ServiceException bad_request for every kind of rejection (the message never contains key material) */
    public static function verify(?string $header, string $rawBody, string $secret, int $now, int $tolerance = self::TOLERANCE_SECONDS): void
    {
        if ($secret === '') {
            throw ServiceException::badRequest('Webhook verification is not configured');
        }
        if ($header === null || $header === '' || strlen($header) > 1024) {
            throw ServiceException::badRequest('Missing signature');
        }
        $timestamp = null;
        $candidates = [];
        foreach (explode(',', $header) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            if ($kv[0] === 't' && ctype_digit($kv[1]) && strlen($kv[1]) <= 12) {
                $timestamp = (int) $kv[1];
            } elseif ($kv[0] === 'v1' && preg_match('/^[0-9a-f]{64}$/', $kv[1])) {
                $candidates[] = $kv[1];
            }
        }
        if ($timestamp === null || !$candidates) {
            throw ServiceException::badRequest('Malformed signature');
        }
        if (abs($now - $timestamp) > $tolerance) {
            throw ServiceException::badRequest('Signature timestamp outside the tolerance');
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        $valid = false;
        foreach ($candidates as $candidate) {
            $valid = hash_equals($expected, $candidate) || $valid;
        }
        if (!$valid) {
            throw ServiceException::badRequest('Invalid signature');
        }
    }
}
