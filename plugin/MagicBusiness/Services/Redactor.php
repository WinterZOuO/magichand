<?php

namespace MagicBusiness\Services;

/**
 * Removes secrets from anything that is about to be logged or returned to a client.
 * Defence in depth for the rule "log errors without exposing sensitive information":
 * callers should not pass secrets in the first place, this catches mistakes.
 */
final class Redactor
{
    public const MASK = '[REDACTED]';

    /** Array keys whose VALUE is always masked (case-insensitive substring match). */
    private const SENSITIVE_KEYS = [
        'pass', 'pwd', 'secret', 'token', 'apikey', 'api_key', 'api-key', 'authorization', 'cookie',
        'salt', 'signature', 'sig', 'private', 'credential', 'cvv', 'cvc', 'card', 'iban', 'account_number',
        'routing', 'whsec', 'bearer', 'session', 'otp',
        // Phase 1: tutors write their payout instructions (bank details) as free text.
        'instruction',
    ];

    /** Redact a free-form string. */
    public static function string(string $text): string
    {
        $patterns = [
            // Authorization: Bearer xxx / Basic xxx
            '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i' => '$1 ' . self::MASK,
            // key=value / key: value / "key":"value" for sensitive keys
            '/((?:pass(?:word)?|pwd|secret|token|api[_-]?key|apikey|authorization|signature|whsec|client_secret)["\']?\s*[:=]\s*["\']?)([^\s"\'&,;}]+)/i' => '$1' . self::MASK,
            // credentials inside URLs: scheme://user:pass@host
            '/(\b[a-z][a-z0-9+.-]*:\/\/)([^\/\s:@]+):([^\/\s@]+)@/i' => '$1$2:' . self::MASK . '@',
            // Stripe / generic provider keys
            '/\b(sk|pk|rk|whsec)_(live|test)?_?[A-Za-z0-9]{10,}\b/' => self::MASK,
            // JSON Web Tokens
            '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/' => self::MASK,
        ];
        foreach ($patterns as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }
        // 13-19 digit runs that pass the Luhn check look like card numbers.
        $text = (string) preg_replace_callback('/\b(?:\d[ -]?){13,19}\b/', static function (array $m): string {
            $digits = preg_replace('/\D/', '', $m[0]);
            return self::luhn((string) $digits) ? '[REDACTED-PAN]' : $m[0];
        }, $text);
        return $text;
    }

    /** Redact a structure of scalars/arrays/objects (depth limited). */
    public static function value($value, int $depth = 0)
    {
        if ($depth > 6) {
            return '[depth-limit]';
        }
        if (is_string($value)) {
            return self::string($value);
        }
        if (is_array($value) || is_object($value)) {
            $out = [];
            foreach ((array) $value as $key => $item) {
                if (is_string($key) && self::isSensitiveKey($key)) {
                    $out[$key] = self::MASK;
                } else {
                    $out[$key] = self::value($item, $depth + 1);
                }
            }
            return $out;
        }
        return $value;
    }

    public static function isSensitiveKey(string $key): bool
    {
        $key = strtolower($key);
        foreach (self::SENSITIVE_KEYS as $needle) {
            if (strpos($key, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    private static function luhn(string $digits): bool
    {
        $len = strlen($digits);
        if ($len < 13 || $len > 19) {
            return false;
        }
        $sum = 0;
        $alt = false;
        for ($i = $len - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = !$alt;
        }
        return $sum % 10 === 0;
    }
}
