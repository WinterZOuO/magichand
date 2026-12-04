<?php

use PHPUnit\Framework\TestCase;

/**
 * Base class for tests that need MariaDB. Creates a private scratch database
 * (mh_test_<random>) per test and drops it afterwards. The account
 * (MH_TEST_DB_USER) can only touch databases matching mh_test_%, so a mistake can never
 * reach real AVideo data.
 */
abstract class DbTestCase extends TestCase
{
    /** @var \mysqli */
    protected $db;
    /** @var string */
    protected $dbName;

    protected function setUp(): void
    {
        $host = getenv('MH_TEST_DB_HOST');
        $user = getenv('MH_TEST_DB_USER');
        $pass = getenv('MH_TEST_DB_PASSWORD');
        if (!$host || !$user || $pass === false || $pass === '') {
            $this->markTestSkipped('MH_TEST_DB_* not set: run via deployment/scripts/run-tests.sh');
        }
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = @new \mysqli($host, $user, $pass, '', (int) (getenv('MH_TEST_DB_PORT') ?: 3306));
        if ($db->connect_errno) {
            $this->fail('cannot connect to the test database server: ' . $db->connect_error);
        }
        $db->set_charset('utf8mb4');
        $this->dbName = 'mh_test_' . bin2hex(random_bytes(6));
        $this->assertTrue($db->query("CREATE DATABASE `{$this->dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"), $db->error);
        $db->select_db($this->dbName);
        $this->db = $db;
    }

    protected function tearDown(): void
    {
        if ($this->db instanceof \mysqli) {
            $this->db->query("DROP DATABASE IF EXISTS `{$this->dbName}`");
            $this->db->close();
        }
    }

    /** @return string[] table names in the scratch schema */
    protected function tables(): array
    {
        $out = [];
        $res = $this->db->query('SHOW TABLES');
        while ($row = $res->fetch_row()) {
            $out[] = $row[0];
        }
        sort($out);
        return $out;
    }

    /** Fresh temp directory for generated migration fixtures. */
    protected function makeMigrationDir(array $files): string
    {
        $dir = sys_get_temp_dir() . '/mh_mig_' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        foreach ($files as $name => $sql) {
            file_put_contents($dir . '/' . $name, $sql);
        }
        return $dir;
    }

    protected function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}
