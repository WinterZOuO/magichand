<?php

use MagicBusiness\Services\Migrator;
use MagicBusiness\Services\SqlSplitter;
use PHPUnit\Framework\TestCase;

/**
 * Static checks of the shipped SQL: naming, rollback pairs, consistency with the Migrator and,
 * above all, the rule "never touch AVideo core tables" (every table named in our SQL is mh_*).
 */
final class SchemaFilesTest extends TestCase
{
    private function migrationFiles(): array
    {
        return glob(MB_PLUGIN_DIR . '/install/migrations/*.sql') ?: [];
    }

    private function allSqlFiles(): array
    {
        return array_merge([MB_PLUGIN_DIR . '/install/install.sql'], $this->migrationFiles());
    }

    public function testInstallSqlMatchesMigratorBootstrapDdl(): void
    {
        $sql = (string) file_get_contents(MB_PLUGIN_DIR . '/install/install.sql');
        $statements = SqlSplitter::split($sql);
        $this->assertCount(1, $statements, 'install.sql must contain exactly the bookkeeping table');
        $this->assertSame(
            preg_replace('/\s+/', ' ', trim(Migrator::TABLE_DDL)),
            preg_replace('/\s+/', ' ', $statements[0])
        );
    }

    public function testInstallSqlIsCompatibleWithAvideosLineBasedExecutor(): void
    {
        // objects/pluginRunDatabaseScript.json.php: skip lines starting with "--", accumulate,
        // run when a line ends with ";".  Reproduce it and require exactly one statement.
        $lines = file(MB_PLUGIN_DIR . '/install/install.sql');
        $statements = [];
        $buffer = '';
        foreach ($lines as $line) {
            if (substr($line, 0, 2) == '--' || $line == '') {
                continue;
            }
            $buffer .= $line;
            if (substr(trim($line), -1, 1) == ';') {
                $statements[] = $buffer;
                $buffer = '';
            }
        }
        $this->assertCount(1, $statements);
        $this->assertSame('', trim($buffer), 'no dangling statement without a terminating semicolon');
    }

    public function testMigrationNamingAndSequence(): void
    {
        $versions = [];
        foreach ($this->migrationFiles() as $file) {
            $base = basename($file);
            if (substr($base, -9) === '.down.sql') {
                continue;
            }
            $this->assertMatchesRegularExpression('/^\d{4}_[a-z0-9_]+\.sql$/', $base);
            $versions[] = (int) substr($base, 0, 4);
        }
        sort($versions);
        $this->assertSame(range(1, count($versions)), $versions, 'versions must be contiguous from 0001');
        $json = json_decode((string) file_get_contents(MB_PLUGIN_DIR . '/version.json'), true);
        $this->assertSame(max($versions), $json['schemaVersion'], 'version.json schemaVersion = highest migration');
    }

    public function testEveryMigrationHasARollback(): void
    {
        foreach ($this->migrationFiles() as $file) {
            if (substr($file, -9) === '.down.sql') {
                continue;
            }
            $this->assertFileExists(substr($file, 0, -4) . '.down.sql', basename($file) . ' has no .down.sql');
        }
    }

    public function testOnlyMhTablesAreTouched(): void
    {
        // "(?<!BEFORE\s)(?<!AFTER\s)UPDATE" keeps trigger headers ("BEFORE UPDATE ON <table>") out of the UPDATE-statement
        // alternative; the trigger alternative below checks the table named after ON instead.
        $verbs = '(?:CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|ALTER\s+TABLE|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|TRUNCATE(?:\s+TABLE)?|INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|(?<!KEY\s)(?<!BEFORE\s)(?<!AFTER\s)UPDATE|DELETE\s+FROM|REFERENCES|RENAME\s+TABLE|CREATE\s+(?:UNIQUE\s+)?INDEX\s+\S+\s+ON|(?:BEFORE|AFTER)\s+(?:INSERT|UPDATE|DELETE)\s+ON)';
        foreach ($this->allSqlFiles() as $file) {
            // strip comments so prose does not trigger the regex
            $sql = preg_replace(['/--[^\n]*/', '/#[^\n]*/', '#/\*.*?\*/#s'], '', (string) file_get_contents($file));
            preg_match_all('/' . $verbs . '\s+`?([A-Za-z0-9_]+)`?/i', (string) $sql, $m);
            foreach ($m[1] as $table) {
                $this->assertStringStartsWith('mh_', $table, basename($file) . " touches non-mh_ table `{$table}`");
            }
        }
        $this->assertNotEmpty($this->allSqlFiles());
    }

    public function testSchemaConventionsOfPhase1(): void
    {
        foreach ($this->migrationFiles() as $file) {
            if (substr($file, -9) === '.down.sql') {
                continue;
            }
            $name = basename($file);
            $sql = preg_replace(['/--[^\n]*/', '#/\*.*?\*/#s'], '', (string) file_get_contents($file));
            // UTC timestamps are written by PHP (Services/Clock): no automatic ON UPDATE / CURRENT_TIMESTAMP behaviour.
            $this->assertDoesNotMatchRegularExpression('/\bON\s+UPDATE\b/i', (string) $sql, "$name: no ON UPDATE clauses");
            $this->assertDoesNotMatchRegularExpression('/DEFAULT\s+(CURRENT_TIMESTAMP|NOW\(|UTC_TIMESTAMP)/i', (string) $sql, "$name: timestamps are written by PHP");
            // Financial history must never be deleted by a cascade.
            $this->assertDoesNotMatchRegularExpression('/\bON\s+DELETE\s+(CASCADE|SET\s+NULL)\b/i', (string) $sql, "$name: no cascading deletes");
            // Every table is InnoDB utf8mb4 (statements split with the same splitter the Migrator uses).
            foreach (SqlSplitter::split((string) file_get_contents($file)) as $statement) {
                if (preg_match('/^\s*CREATE\s+TABLE/i', $statement)) {
                    $this->assertMatchesRegularExpression('/ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci/', $statement, "$name: engine/charset");
                }
            }
            // Money is integer minor units: every *_minor column DEFINITION (line starting with two spaces) is BIGINT.
            preg_match_all('/^  `([a-z_]*_minor)`\s+([A-Z]+)/m', (string) $sql, $cols, PREG_SET_ORDER);
            foreach ($cols as $c) {
                $this->assertSame('BIGINT', $c[2], "$name: column {$c[1]} must be BIGINT (integer minor units)");
            }
            // Every currency column is CHAR(3) (explicit currency on every money row).
            preg_match_all('/^  `currency`\s+([A-Z]+\(\d+\))/m', (string) $sql, $cur);
            foreach ($cur[1] as $type) {
                $this->assertSame('CHAR(3)', $type, "$name: currency must be CHAR(3)");
            }
        }
    }

    public function testAppendOnlyTablesHaveTriggers(): void
    {
        $all = '';
        foreach ($this->migrationFiles() as $file) {
            if (substr($file, -9) !== '.down.sql') {
                $all .= (string) file_get_contents($file);
            }
        }
        foreach (['mh_audit_logs', 'mh_ledger_txns', 'mh_wallet_ledger', 'mh_referrals'] as $table) {
            $this->assertMatchesRegularExpression('/BEFORE UPDATE ON `' . $table . '`/', $all, "$table needs a no-update trigger");
            $this->assertMatchesRegularExpression('/BEFORE DELETE ON `' . $table . '`/', $all, "$table needs a no-delete trigger");
        }
    }

    public function testSqlDoesNotContainForbiddenStatements(): void
    {
        foreach ($this->allSqlFiles() as $file) {
            $sql = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/\b(DROP\s+DATABASE|CREATE\s+DATABASE|GRANT|REVOKE|SET\s+GLOBAL|LOAD\s+DATA|INTO\s+OUTFILE)\b/i', $sql, basename($file));
        }
    }

    public function testShippedFilesUseLfLineEndings(): void
    {
        $files = array_merge($this->allSqlFiles(), glob(MB_PLUGIN_DIR . '/*.php') ?: [], glob(MB_PLUGIN_DIR . '/Services/*.php') ?: []);
        foreach ($files as $file) {
            $this->assertStringNotContainsString("\r", (string) file_get_contents($file), basename($file) . ' has CRLF line endings');
        }
    }
}
