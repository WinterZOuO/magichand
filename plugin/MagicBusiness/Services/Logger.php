<?php

namespace MagicBusiness\Services;

/**
 * Plugin logger. Writes through AVideo's own _error_log() (so lines land in the AVideo
 * log / docker stdout together with the rest of the platform) and ALWAYS passes message
 * and context through Redactor first.
 *
 * Levels: error < warning < info < debug (a message is written if its level is at or
 * below the configured threshold). Tests can install a sink with setSink().
 */
final class Logger
{
    public const ERROR = 'error';
    public const WARNING = 'warning';
    public const INFO = 'info';
    public const DEBUG = 'debug';

    private const ORDER = [self::ERROR => 0, self::WARNING => 1, self::INFO => 2, self::DEBUG => 3];

    /** @var callable|null fn(string $level, string $line): void */
    private static $sink = null;
    /** @var string|null forced threshold (tests); null = read plugin config */
    private static $threshold = null;

    public static function setSink(?callable $sink): void
    {
        self::$sink = $sink;
    }

    public static function setThreshold(?string $level): void
    {
        self::$threshold = $level;
    }

    public static function error(string $message, array $context = []): void
    {
        self::log(self::ERROR, $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::log(self::WARNING, $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::log(self::INFO, $message, $context);
    }

    public static function debug(string $message, array $context = []): void
    {
        self::log(self::DEBUG, $message, $context);
    }

    public static function log(string $level, string $message, array $context = []): void
    {
        if (!isset(self::ORDER[$level]) || self::ORDER[$level] > self::ORDER[self::currentThreshold()]) {
            return;
        }
        $line = '[MagicBusiness] ' . Redactor::string($message);
        if ($context) {
            $json = json_encode(Redactor::value($context), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $line .= ' ' . $json;
        }
        // keep one line per entry, bounded
        $line = substr(str_replace(["\r", "\n"], ' ', $line), 0, 4000);

        if (self::$sink !== null) {
            (self::$sink)($level, $line);
            return;
        }
        if (function_exists('_error_log')) {
            // AVideo: (message, type). AVideoLog::$ERROR / $WARNING / $DEBUG are static props.
            $type = null;
            if (class_exists('AVideoLog', false)) {
                $type = $level === self::ERROR ? \AVideoLog::$ERROR : ($level === self::WARNING ? \AVideoLog::$WARNING : \AVideoLog::$DEBUG);
            }
            $type === null ? _error_log($line) : _error_log($line, $type);
            return;
        }
        error_log($line);
    }

    private static function currentThreshold(): string
    {
        if (self::$threshold !== null && isset(self::ORDER[self::$threshold])) {
            return self::$threshold;
        }
        $level = self::WARNING;
        try {
            if (class_exists('AVideoPlugin', false) && class_exists('MagicBusiness', false)) {
                $obj = \AVideoPlugin::getDataObjectIfEnabled(\MagicBusiness::NAME);
                if ($obj && isset($obj->logLevel)) {
                    $level = \MagicBusiness::optionValue($obj->logLevel, self::WARNING);
                }
            }
        } catch (\Throwable $e) {
            // never let logging break a request
        }
        return isset(self::ORDER[$level]) ? $level : self::WARNING;
    }
}
