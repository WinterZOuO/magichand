<?php

namespace MagicBusiness\Services;

/**
 * Read-only status/health data for the admin page and the status API, plus the single
 * entry point that applies migrations with AVideo's own DB connection.
 * Never returns secrets (no DB credentials, no keys, no cookies).
 */
final class StatusService
{
    /** @return string absolute path of install/migrations */
    public static function migrationsDir(): string
    {
        return MAGICBUSINESS_DIR . '/install/migrations';
    }

    /** AVideo's shared mysqli connection ($global['mysqli']). */
    public static function db(): \mysqli
    {
        global $global;
        if (empty($global['mysqli']) || !($global['mysqli'] instanceof \mysqli)) {
            throw new \RuntimeException('AVideo database connection is not available');
        }
        return $global['mysqli'];
    }

    public static function migrator(): Migrator
    {
        return new Migrator(self::db(), self::migrationsDir());
    }

    /** @return array{ok:bool,applied:int[],error:?string} */
    public static function runMigrations(): array
    {
        return self::migrator()->migrate();
    }

    /**
     * @param bool $detailed true for administrators only
     */
    public static function collect(bool $detailed): array
    {
        $info = \MagicBusiness::versionInfo();
        $data = [
            'ok' => true,
            'plugin' => \MagicBusiness::NAME,
            'version' => $info['version'] ?? 'unknown',
            'phase' => $info['phase'] ?? 'unknown',
        ];
        if (!$detailed) {
            return $data;
        }
        try {
            $status = self::migrator()->status();
            $data['database'] = [
                'migrationsTable' => $status['table_exists'],
                'applied' => array_values(array_map(static function ($r) {
                    return ['version' => $r['version'], 'name' => $r['name'], 'appliedAtUtc' => $r['applied_at']];
                }, $status['applied'])),
                'pending' => array_keys($status['pending']),
                'drift' => array_keys($status['drift']),
                'unknown' => array_keys($status['unknown']),
                'schemaTarget' => (int) ($info['schemaVersion'] ?? 0),
            ];
            $data['ok'] = $status['table_exists'] && !$status['pending'] && !$status['drift'];
        } catch (\Throwable $e) {
            $data['ok'] = false;
            $data['database'] = ['error' => Redactor::string(substr($e->getMessage(), 0, 200))];
        }
        global $global;
        $data['avideo'] = [
            'release' => getenv('MAGICHAND_AVIDEO_REF') ?: 'unknown',
            'commit' => getenv('MAGICHAND_AVIDEO_COMMIT') ?: 'unknown',
            'dbSchemaVersion' => (isset($GLOBALS['config']) && is_object($GLOBALS['config']) && method_exists($GLOBALS['config'], 'getVersion')) ? $GLOBALS['config']->getVersion() : 'unknown',
            'php' => PHP_VERSION,
        ];
        $data['config'] = [
            'logLevel' => \MagicBusiness::optionValue(self::pluginConfig()->logLevel ?? null, 'warning'),
            'playbackProbeMode' => \MagicBusiness::optionValue(self::pluginConfig()->playbackProbeMode ?? null, 'off'),
        ];
        return $data;
    }

    private static function pluginConfig(): \stdClass
    {
        $obj = class_exists('AVideoPlugin') ? \AVideoPlugin::getDataObjectIfEnabled(\MagicBusiness::NAME) : false;
        return is_object($obj) ? $obj : new \stdClass();
    }
}
