<?php

namespace MagicBusiness\Services;

/** Integer minor-unit money helpers. No floats anywhere in financial code. */
final class Money
{
    /** Supported currencies and their minor-unit exponent (HKD cents = 2). */
    public const CURRENCIES = ['HKD' => 2, 'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CNY' => 2, 'JPY' => 0];
    /** Upper bound for any single amount (about 10 billion major units): keeps gross * bps inside 64-bit. */
    public const MAX_MINOR = 1000000000000;

    public static function isSupportedCurrency(string $currency): bool
    {
        return isset(self::CURRENCIES[$currency]);
    }

    /**
     * Split a gross amount between platform and tutor. Platform share is rounded half up, the tutor gets the
     * remainder, so platform + tutor = gross always.
     * @return array{0:int,1:int} [platformMinor, tutorMinor]
     */
    public static function split(int $grossMinor, int $platformBps): array
    {
        if ($grossMinor < 0 || $grossMinor > self::MAX_MINOR) {
            throw new \InvalidArgumentException('gross amount out of range');
        }
        if ($platformBps < 0 || $platformBps > 10000) {
            throw new \InvalidArgumentException('platform_bps must be between 0 and 10000');
        }
        $platform = intdiv($grossMinor * $platformBps + 5000, 10000);
        return [$platform, $grossMinor - $platform];
    }

    /** "HKD 100.00" (no floats). */
    public static function format(int $minor, string $currency): string
    {
        $exp = self::CURRENCIES[$currency] ?? 2;
        $neg = $minor < 0;
        $abs = abs($minor);
        if ($exp === 0) {
            $text = (string) $abs;
        } else {
            $div = 10 ** $exp;
            $text = intdiv($abs, $div) . '.' . str_pad((string) ($abs % $div), $exp, '0', STR_PAD_LEFT);
        }
        return $currency . ' ' . ($neg ? '-' : '') . $text;
    }

    /** Parse user input like "58" or "58.5" or "58.50" into minor units. Strict: no sign, no thousands separators. */
    public static function parseMajor(string $input, string $currency): int
    {
        $exp = self::CURRENCIES[$currency] ?? null;
        if ($exp === null) {
            throw ServiceException::validation('Unsupported currency');
        }
        $input = trim($input);
        $pattern = $exp === 0 ? '/^\d{1,12}$/' : '/^\d{1,12}(\.\d{1,' . $exp . '})?$/';
        if (!preg_match($pattern, $input)) {
            throw ServiceException::validation('Invalid amount');
        }
        $parts = explode('.', $input);
        $minor = (int) $parts[0] * (10 ** $exp);
        if (isset($parts[1])) {
            $minor += (int) str_pad($parts[1], $exp, '0');
        }
        if ($minor > self::MAX_MINOR) {
            throw ServiceException::validation('Amount too large');
        }
        return $minor;
    }

    /** Plain decimal text of an amount for an edit field: 10050 HKD -> "100.50" (the inverse of parseMajor). */
    public static function toMajor(int $minor, string $currency): string
    {
        return substr(self::format($minor, $currency), strlen($currency) + 1);
    }

    /** Parse a percentage such as "15", "12.5" or "12.50" into basis points (0 to 10000). Strict, no sign. */
    public static function parsePercent(string $input): int
    {
        $input = trim($input);
        if (!preg_match('/^(\d{1,3})(\.(\d{1,2}))?$/', $input, $m)) {
            throw ServiceException::validation('Invalid percentage');
        }
        $bps = (int) $m[1] * 100 + (isset($m[3]) ? (int) str_pad($m[3], 2, '0') : 0);
        if ($bps > 10000) {
            throw ServiceException::validation('A percentage cannot be more than 100');
        }
        return $bps;
    }

    /** Add whole days or months/quarters/years to an instant (UTC). Month arithmetic clamps to the last day. */
    public static function addInterval(\DateTimeImmutable $from, string $interval): \DateTimeImmutable
    {
        $months = ['MONTH' => 1, 'QUARTER' => 3, 'YEAR' => 12][$interval] ?? null;
        if ($months === null) {
            throw new \InvalidArgumentException('unknown interval');
        }
        $day = (int) $from->format('j');
        $first = $from->modify('first day of this month')->modify('+' . $months . ' months');
        $last = (int) $first->format('t');
        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min($day, $last));
    }
}
