<?php

namespace MagicBusiness\Services;

/** Server-side input validation. Every portal action runs its inputs through here before any service call. */
final class Validator
{
    public static function id($value, string $field = 'id'): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9]\d{0,17}$/', $value)) {
            return (int) $value;
        }
        throw ServiceException::validation("Invalid $field");
    }

    public static function intRange($value, int $min, int $max, string $field = 'value'): int
    {
        if (is_string($value) && preg_match('/^-?\d{1,18}$/', $value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw ServiceException::validation("Invalid $field");
        }
        return $value;
    }

    public static function text($value, int $min, int $max, string $field = 'text'): string
    {
        if (!is_string($value) && !is_int($value)) {
            throw ServiceException::validation("Invalid $field");
        }
        $text = trim(str_replace("\0", '', (string) $value));
        $len = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($len < $min || $len > $max) {
            throw ServiceException::validation("$field must be between $min and $max characters");
        }
        return $text;
    }

    public static function optionalText($value, int $max, string $field = 'text'): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        return self::text($value, 1, $max, $field);
    }

    /** @param string[] $allowed */
    public static function enum($value, array $allowed, string $field = 'value'): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw ServiceException::validation("Invalid $field");
        }
        return $value;
    }

    public static function currency($value): string
    {
        if (!is_string($value) || !Money::isSupportedCurrency($value)) {
            throw ServiceException::validation('Unsupported currency');
        }
        return $value;
    }

    /** Identifier used in URLs and references: letters, digits, dash, underscore. */
    public static function token($value, int $min = 1, int $max = 120, string $field = 'reference'): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_.-]{' . $min . ',' . $max . '}$/', $value)) {
            throw ServiceException::validation("Invalid $field");
        }
        return $value;
    }

    public static function flag($value): int
    {
        return in_array($value, [1, '1', true, 'on', 'true', 'yes'], true) ? 1 : 0;
    }
}
