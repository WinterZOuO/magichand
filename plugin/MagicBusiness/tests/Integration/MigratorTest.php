<?php

use MagicBusiness\Services\Logger;
use MagicBusiness\Services\Migrator;

/**
 * Real MariaDB, scratch schema. Covers: fresh install, idempotent re-run, upgrade v1 -> v2,
 * checksum drift, failure handling (nothing recorded), ordering, rollback, UTC bookkeeping,
 * and the shipped production migrations.
 */
final class MigratorTest extends DbTestCase
{
    private $dirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Logger::setSink(static function (): void {
        }); // keep test output clean
    }

    protected function tearDown(): void
    {
        Logger::setSink(null);
        foreach ($this->dirs as $d) {
            $this->removeDir($d);
        }
        parent::tearDown();
    }

    private function dir(array $files): string
    {
        return $this->dirs[] = $this->makeMigrationDir($files);
    }

    private const V1 = [
        '0001_create_t1.sql' => "CREATE TABLE IF NOT EXISTS mh_t1 (id INT NOT NULL PRIMARY KEY);\n",
        '0001_create_t1.down.sql' => "DROP TABLE IF EXISTS mh_t1;\n",
    ];
    private const V2 = [
        '0002_alter_t1.sql' => "ALTER TABLE mh_t1 ADD COLUMN name VARCHAR(20) NULL;\nINSERT INTO mh_t1 (id, name) VALUES (1, 'semi;colon');\n",
        // A rollback must undo the data it inserted as well as the schema change.
        '0002_alter_t1.down.sql' => "DELETE FROM mh_t1 WHERE id = 1;\nALTER TABLE mh_t1 DROP COLUMN name;\n",
    ];

    public function testFreshInstallCreatesBookkeepingAndTables(): void
    {
        $m = new Migrator($this->db, $this->dir(self::V1));
        $r = $m->migrate();
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame([1], $r['applied']);
        $this->assertSame(['mh_schema_migrations', 'mh_t1'], $this->tables());
    }

    public function testSecondRunIsANoOp(): void
    {
        $m = new Migrator($this->db, $this->dir(self::V1));
        $m->migrate();
        $r = $m->migrate();
        $this->assertTrue($r['ok']);
        $this->assertSame([], $r['applied']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM mh_schema_migrations')->fetch_row()[0]);
    }

    public function testUpgradeAppliesOnlyNewMigrationsAndKeepsData(): void
    {
        $m1 = new Migrator($this->db, $this->dir(self::V1));
        $m1->migrate();
        $this->db->query('INSERT INTO mh_t1 (id) VALUES (7)');

        $m2 = new Migrator($this->db, $this->dir(self::V1 + self::V2));
        $status = $m2->status();
        $this->assertSame([2], array_keys($status['pending']));
        $r = $m2->migrate();
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame([2], $r['applied']);

        $this->assertSame('1', $this->db->query('SELECT COUNT(*) FROM mh_t1 WHERE id = 7')->fetch_row()[0], 'existing row survived the upgrade');
        $this->assertSame('semi;colon', $this->db->query('SELECT name FROM mh_t1 WHERE id = 1')->fetch_row()[0], 'semicolon inside a string literal must survive');
    }

    public function testAppliedAtIsUtc(): void
    {
        $this->db->query("SET time_zone = '+08:00'"); // a non-UTC session must not matter
        $m = new Migrator($this->db, $this->dir(self::V1));
        $m->migrate();
        $diff = (int) $this->db->query('SELECT ABS(TIMESTAMPDIFF(SECOND, applied_at, UTC_TIMESTAMP())) FROM mh_schema_migrations')->fetch_row()[0];
        $this->assertLessThan(30, $diff, 'applied_at must be recorded in UTC');
    }

    public function testChecksumDriftBlocksFurtherMigrations(): void
    {
        $dir = $this->dir(self::V1);
        $m = new Migrator($this->db, $dir);
        $m->migrate();
        file_put_contents($dir . '/0001_create_t1.sql', "CREATE TABLE IF NOT EXISTS mh_t1 (id BIGINT NOT NULL PRIMARY KEY);\n");
        file_put_contents($dir . '/0002_x.sql', "CREATE TABLE IF NOT EXISTS mh_t2 (id INT);\n");
        $this->assertSame([1], array_keys($m->status()['drift']));
        $r = $m->migrate();
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('modified after being applied', (string) $r['error']);
        $this->assertNotContains('mh_t2', $this->tables(), 'nothing may run while drift exists');
    }

    public function testCrlfCheckoutDoesNotCauseDrift(): void
    {
        $dir = $this->dir(self::V1);
        $m = new Migrator($this->db, $dir);
        $m->migrate();
        file_put_contents($dir . '/0001_create_t1.sql', str_replace("\n", "\r\n", (string) file_get_contents($dir . '/0001_create_t1.sql')));
        $this->assertSame([], $m->status()['drift']);
    }

    public function testFailedMigrationIsNotRecordedAndStopsTheRun(): void
    {
        $dir = $this->dir(self::V1 + [
            '0002_bad.sql' => "CREATE TABLE mh_ok (id INT);\nTHIS IS NOT SQL password=hunter2hunter2;\n",
            '0003_never.sql' => "CREATE TABLE mh_never (id INT);\n",
        ]);
        $m = new Migrator($this->db, $dir);
        $r = $m->migrate();
        $this->assertFalse($r['ok']);
        $this->assertSame([1], $r['applied']);
        $this->assertStringContainsString('0002_bad', (string) $r['error']);
        $this->assertStringNotContainsString('hunter2hunter2', (string) $r['error'], 'error text must not echo statement contents');
        $versions = array_keys($m->status()['applied']);
        $this->assertSame([1], $versions, 'failed migration must not be recorded');
        $this->assertNotContains('mh_never', $this->tables());
    }

    public function testOutOfOrderMigrationIsRefused(): void
    {
        $dir = $this->dir(self::V1 + self::V2);
        (new Migrator($this->db, $dir))->migrate();
        file_put_contents($dir . '/0000_late.sql', 'SELECT 1;');
        // 0000 is below 0001 but not applied -> out of order
        $r = (new Migrator($this->db, $dir))->migrate();
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('older than an already applied', (string) $r['error']);
    }

    public function testRollbackRevertsLatestMigrationOnly(): void
    {
        $m = new Migrator($this->db, $this->dir(self::V1 + self::V2));
        $m->migrate();
        $r = $m->rollback(1);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame([2], $r['reverted']);
        $cols = [];
        $res = $this->db->query('SHOW COLUMNS FROM mh_t1');
        while ($row = $res->fetch_assoc()) {
            $cols[] = $row['Field'];
        }
        $this->assertSame(['id'], $cols);
        $this->assertSame([1], array_keys($m->status()['applied']));

        $again = $m->migrate();
        $this->assertTrue($again['ok'], (string) $again['error']);
        $this->assertSame([2], $again['applied'], 'rolled-back migration can be re-applied');
    }

    public function testRollbackWithoutDownFileFailsSafely(): void
    {
        $m = new Migrator($this->db, $this->dir(['0001_a.sql' => 'CREATE TABLE IF NOT EXISTS mh_a (id INT);']));
        $m->migrate();
        $r = $m->rollback(1);
        $this->assertFalse($r['ok']);
        $this->assertContains('mh_a', $this->tables());
    }

    public function testInvalidFileNamesAndDuplicatesAreRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        (new Migrator($this->db, $this->dir(['001_short.sql' => 'SELECT 1;'])))->discover();
    }

    public function testShippedProductionMigrationsInstallAndRollBack(): void
    {
        $m = new Migrator($this->db, MB_PLUGIN_DIR . '/install/migrations');
        $r = $m->migrate();
        $this->assertTrue($r['ok'], (string) $r['error']);
        foreach ($this->tables() as $table) {
            $this->assertStringStartsWith('mh_', $table);
        }
        $this->assertContains('mh_plugin_meta', $this->tables());
        $meta = $this->db->query("SELECT meta_value FROM mh_plugin_meta WHERE meta_key = 'installed_at_utc'")->fetch_row()[0];
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $meta);

        $down = $m->rollback(count($m->status()['applied']));
        $this->assertTrue($down['ok'], (string) $down['error']);
        $this->assertSame(['mh_schema_migrations'], $this->tables());
    }
}
