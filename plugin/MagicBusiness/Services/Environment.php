<?php

namespace MagicBusiness\Services;

/**
 * The deployment environment marker (MH_ENV) and the ONE rule for development-only features.
 *
 * MH_ENV is "development" or "production". Unset, empty or any other value (a typo, "staging", "Development") means
 * PRODUCTION: the safe reading wins. A development-only feature (the payment simulator, the playback probe) is active
 * only when BOTH its own flag is exactly "1" AND MH_ENV is exactly "development". A production host can therefore never
 * run them, whatever its flags say (a .env copied from a development machine included): fail closed.
 *
 * Pure functions over the strings the caller read from the environment (getenv() or the Container's explicit
 * environment). The one side effect is one log line per feature and process when a feature that was asked for is
 * refused. It goes through Logger (hence Redactor) and names the feature and the normalised environment only: no
 * secret and not even the raw MH_ENV value, which could be anything.
 */
final class Environment
{
    /** Name of the environment variable that carries the marker. */
    public const VARIABLE = 'MH_ENV';
    public const DEVELOPMENT = 'development';
    public const PRODUCTION = 'production';

    /** @var array<string,bool> features already reported as refused in this process */
    private static $reported = [];

    /** "development" only for the exact value "development"; everything else is "production". */
    public static function name(?string $value): string
    {
        return $value === self::DEVELOPMENT ? self::DEVELOPMENT : self::PRODUCTION;
    }

    public static function isDevelopment(?string $value): bool
    {
        return self::name($value) === self::DEVELOPMENT;
    }

    /**
     * May a development-only feature run?
     *
     * @param string      $feature human name used in the log line, e.g. "payment simulator"
     * @param bool        $flagOn  the feature's own switch (its environment flag is exactly "1")
     * @param string|null $value   raw MH_ENV (null = not set)
     */
    public static function allowsDevFeature(string $feature, bool $flagOn, ?string $value): bool
    {
        if (!$flagOn) {
            return false;               // not asked for: nothing to enforce, nothing to report
        }
        if (self::isDevelopment($value)) {
            return true;
        }
        self::reportRefusal($feature, $value);
        return false;
    }

    /** Forget which refusals were already logged (tests only: the production code logs once per process). */
    public static function forgetReported(): void
    {
        self::$reported = [];
    }

    private static function reportRefusal(string $feature, ?string $value): void
    {
        if (isset(self::$reported[$feature])) {
            return;
        }
        self::$reported[$feature] = true;
        Logger::warning(
            'development-only feature refused: its flag is on but ' . self::VARIABLE . ' is not "development"; set ' . self::VARIABLE . '=development on a development host, or switch the flag off',
            ['feature' => $feature, 'environment' => self::describe($value)]
        );
    }

    /** What to say about a raw value in a log line: a fixed word, never the value. */
    private static function describe(?string $value): string
    {
        if ($value === null || $value === '') {
            return 'unset (treated as production)';
        }
        return $value === self::PRODUCTION ? self::PRODUCTION : 'unrecognised (treated as production)';
    }
}
