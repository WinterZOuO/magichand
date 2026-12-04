<?php

namespace MagicBusiness\Services;

/**
 * Versioned schema migrations for the mh_ tables.
 *
 * Why not only AVideo's mechanism? AVideo's plugin updater (PluginAbstract::updateScript(),
 * install/updateV<x.y>.sql) splits SQL with explode(";"), has no checksum, no ordering
 * guarantee beyond version_compare, and no rollback. This runner keeps AVideo's entry
 * points (updateScript() and install/install.sql call into / match it) but adds:
 *   - one numbered file per change: install/migrations/NNNN_name.sql  (+ optional NNNN_name.down.sql)
 *   - a record per applied migration in mh_schema_migrations (version, name, sha256, UTC time)
 *   - checksum verification (an already-applied file must never be edited -> "drift")
 *   - strict ordering, a DB-level advisory lock against concurrent runs, rollback of the latest N
 *
 * LIMITATION (MariaDB/MySQL): DDL statements commit implicitly, so a migration is NOT atomic.
 * Write migrations idempotently (IF NOT EXISTS / IF EXISTS); a failed migration is not recorded
 * and can be re-run after the cause is fixed.
 */
final class Migrator
{
    public const TABLE = 'mh_schema_migrations';

    /** Must stay identical to install/install.sql (checked by a unit test). */
    public const TABLE_DDL = <<<'SQL'
CREATE TABLE IF NOT EXISTS `mh_schema_migrations` (
  `version` INT UNSIGNED NOT NULL,
  `name` VARCHAR(128) NOT NULL,
  `checksum` CHAR(64) NOT NULL,
  `applied_at` DATETIME NOT NULL COMMENT 'UTC',
  `execution_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /** @var \mysqli */
    private $db;
    /** @var string */
    private $dir;

    public function __construct(\mysqli $db, string $migrationsDir)
    {
        $this->db = $db;
        $this->dir = rtrim($migrationsDir, '/\\');
    }

    /**
     * Migration files found on disk, keyed by version, ascending.
     * @return array<int, array{version:int,name:string,file:string,down:?string,checksum:string}>
     */
    public function discover(): array
    {
        $found = [];
        foreach (glob($this->dir . '/*.sql') ?: [] as $file) {
            $base = basename($file);
            if (substr($base, -9) === '.down.sql') {
                continue;
            }
            if (!preg_match('/^(\d{4})_([a-z0-9_]+)\.sql$/', $base, $m)) {
                throw new \RuntimeException("Invalid migration file name: {$base} (expected NNNN_snake_case.sql)");
            }
            $version = (int) $m[1];
            if (isset($found[$version])) {
                throw new \RuntimeException("Duplicate migration version {$m[1]}");
            }
            $down = $this->dir . '/' . $m[1] . '_' . $m[2] . '.down.sql';
            $contents = (string) file_get_contents($file);
            $found[$version] = [
                'version' => $version,
                'name' => $m[2],
                'file' => $file,
                'down' => is_file($down) ? $down : null,
                'checksum' => hash('sha256', $this->normalize($contents)),
            ];
        }
        ksort($found);
        return $found;
    }

    /** Create the bookkeeping table if needed (same DDL as install/install.sql). */
    public function ensureTable(): void
    {
        $this->exec(self::TABLE_DDL);
    }

    /**
     * @return array{applied:array,pending:array,drift:array,unknown:array,out_of_order:array,table_exists:bool}
     */
    public function status(): array
    {
        $available = $this->discover();
        $exists = $this->tableExists();
        $applied = $exists ? $this->appliedRows() : [];

        $pending = $drift = $unknown = $outOfOrder = [];
        $maxApplied = $applied ? max(array_keys($applied)) : 0;
        foreach ($available as $version => $m) {
            if (!isset($applied[$version])) {
                $pending[$version] = $m;
                if ($version < $maxApplied) {
                    $outOfOrder[$version] = $m;
                }
            } elseif (!hash_equals($applied[$version]['checksum'], $m['checksum'])) {
                $drift[$version] = ['version' => $version, 'name' => $m['name'], 'recorded' => $applied[$version]['checksum'], 'current' => $m['checksum']];
            }
        }
        foreach ($applied as $version => $row) {
            if (!isset($available[$version])) {
                $unknown[$version] = $row;
            }
        }
        return [
            'applied' => $applied,
            'pending' => $pending,
            'drift' => $drift,
            'unknown' => $unknown,
            'out_of_order' => $outOfOrder,
            'table_exists' => $exists,
        ];
    }

    /**
     * Apply all pending migrations (or up to $target).
     * @return array{ok:bool,applied:int[],error:?string}
     */
    public function migrate(?int $target = null): array
    {
        $result = ['ok' => false, 'applied' => [], 'error' => null];
        if (!$this->lock()) {
            $result['error'] = 'could not obtain the migration lock (another run in progress?)';
            return $result;
        }
        try {
            $this->ensureTable();
            $status = $this->status();
            if ($status['drift']) {
                $result['error'] = 'applied migration(s) were modified after being applied: ' . implode(', ', array_keys($status['drift']));
                return $result;
            }
            if ($status['out_of_order']) {
                $result['error'] = 'pending migration(s) older than an already applied one: ' . implode(', ', array_keys($status['out_of_order']));
                return $result;
            }
            foreach ($status['pending'] as $version => $m) {
                if ($target !== null && $version > $target) {
                    break;
                }
                $started = microtime(true);
                try {
                    $this->runFile($m['file']);
                } catch (\Throwable $e) {
                    $result['error'] = sprintf('migration %04d_%s failed: %s', $version, $m['name'], $this->safeError($e));
                    Logger::error('migration failed', ['version' => $version, 'name' => $m['name'], 'error' => $this->safeError($e)]);
                    return $result;
                }
                $ms = (int) round((microtime(true) - $started) * 1000);
                $this->record($m, $ms);
                $result['applied'][] = $version;
                Logger::info('migration applied', ['version' => $version, 'name' => $m['name'], 'ms' => $ms]);
            }
            $result['ok'] = true;
            return $result;
        } finally {
            $this->unlock();
        }
    }

    /**
     * Revert the latest $steps applied migrations using their .down.sql files.
     * @return array{ok:bool,reverted:int[],error:?string}
     */
    public function rollback(int $steps = 1): array
    {
        $result = ['ok' => false, 'reverted' => [], 'error' => null];
        if ($steps < 1) {
            $result['error'] = 'steps must be >= 1';
            return $result;
        }
        if (!$this->lock()) {
            $result['error'] = 'could not obtain the migration lock (another run in progress?)';
            return $result;
        }
        try {
            $available = $this->discover();
            $applied = $this->tableExists() ? $this->appliedRows() : [];
            krsort($applied);
            foreach (array_slice($applied, 0, $steps, true) as $version => $row) {
                $m = $available[$version] ?? null;
                if ($m === null || $m['down'] === null) {
                    $result['error'] = sprintf('no down migration for version %04d; cannot roll back further', $version);
                    return $result;
                }
                try {
                    $this->runFile($m['down']);
                } catch (\Throwable $e) {
                    $result['error'] = sprintf('rollback of %04d_%s failed: %s', $version, $m['name'], $this->safeError($e));
                    return $result;
                }
                $stmt = $this->db->prepare('DELETE FROM `' . self::TABLE . '` WHERE `version` = ?');
                $stmt->bind_param('i', $version);
                $stmt->execute();
                $stmt->close();
                $result['reverted'][] = $version;
                Logger::info('migration rolled back', ['version' => $version, 'name' => $m['name']]);
            }
            $result['ok'] = true;
            return $result;
        } finally {
            $this->unlock();
        }
    }

    // ------------------------------------------------------------------ internals ----

    /** Make checksums independent of CRLF/LF checkouts. */
    private function normalize(string $sql): string
    {
        return str_replace("\r\n", "\n", $sql);
    }

    private function runFile(string $file): void
    {
        $sql = $this->normalize((string) file_get_contents($file));
        foreach (SqlSplitter::split($sql) as $statement) {
            $this->exec($statement);
        }
    }

    private function exec(string $sql): void
    {
        // Works whether mysqli is in exception mode (MYSQLI_REPORT_STRICT) or silent mode.
        $ok = $this->db->query($sql);
        if ($ok === false) {
            throw new \RuntimeException('SQL error ' . $this->db->errno . ': ' . $this->db->error);
        }
        if ($ok instanceof \mysqli_result) {
            $ok->free();
        }
    }

    private function record(array $m, int $ms): void
    {
        $stmt = $this->db->prepare('INSERT INTO `' . self::TABLE . '` (`version`,`name`,`checksum`,`applied_at`,`execution_ms`) VALUES (?,?,?,UTC_TIMESTAMP(),?)');
        $stmt->bind_param('issi', $m['version'], $m['name'], $m['checksum'], $ms);
        $stmt->execute();
        $stmt->close();
    }

    private function tableExists(): bool
    {
        $res = $this->db->query("SHOW TABLES LIKE '" . self::TABLE . "'");
        if ($res === false) {
            return false;
        }
        $exists = $res->num_rows > 0;
        $res->free();
        return $exists;
    }

    /** @return array<int, array{version:int,name:string,checksum:string,applied_at:string,execution_ms:int}> */
    private function appliedRows(): array
    {
        $rows = [];
        $res = $this->db->query('SELECT `version`,`name`,`checksum`,`applied_at`,`execution_ms` FROM `' . self::TABLE . '` ORDER BY `version`');
        if ($res === false) {
            return $rows;
        }
        while ($row = $res->fetch_assoc()) {
            $row['version'] = (int) $row['version'];
            $row['execution_ms'] = (int) $row['execution_ms'];
            $rows[$row['version']] = $row;
        }
        $res->free();
        return $rows;
    }

    private function lockName(): string
    {
        $res = $this->db->query('SELECT DATABASE()');
        $row = $res ? $res->fetch_row() : [''];
        return 'mh_migrate_' . substr(sha1((string) ($row[0] ?? '')), 0, 16);
    }

    private function lock(): bool
    {
        $stmt = $this->db->prepare('SELECT GET_LOCK(?, 10)');
        $name = $this->lockName();
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $got = 0;
        $stmt->bind_result($got);
        $stmt->fetch();
        $stmt->close();
        return (int) $got === 1;
    }

    private function unlock(): void
    {
        $stmt = $this->db->prepare('SELECT RELEASE_LOCK(?)');
        $name = $this->lockName();
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $stmt->close();
    }

    /** Error text without SQL text, credentials or file contents. */
    private function safeError(\Throwable $e): string
    {
        return Redactor::string(substr($e->getMessage(), 0, 300));
    }
}
