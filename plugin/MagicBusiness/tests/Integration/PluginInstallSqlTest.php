<?php

/**
 * install/install.sql is executed by AVideo's OWN line-based runner
 * (objects/pluginRunDatabaseScript.json.php / install/installPluginsTables.php).
 * Re-implement that runner here and prove our file works with it, end to end, then that the
 * Migrator takes over without conflict.
 */
final class PluginInstallSqlTest extends DbTestCase
{
    private function runLikeAvideo(string $file): void
    {
        $templine = '';
        foreach (file($file) as $line) {
            if (substr($line, 0, 2) == '--' || $line == '') {
                continue;
            }
            $templine .= $line;
            if (substr(trim($line), -1, 1) == ';') {
                $this->assertTrue($this->db->query($templine), $this->db->error);
                $templine = '';
            }
        }
    }

    public function testInstallSqlRunsWithAvideosExecutorAndIsIdempotent(): void
    {
        $file = MB_PLUGIN_DIR . '/install/install.sql';
        $this->runLikeAvideo($file);
        $this->runLikeAvideo($file); // AVideo may run it repeatedly (CREATE ... IF NOT EXISTS)
        $this->assertSame(['mh_schema_migrations'], $this->tables());
    }

    public function testMigratorAdoptsTablesCreatedByInstallSql(): void
    {
        $this->runLikeAvideo(MB_PLUGIN_DIR . '/install/install.sql');
        $m = new \MagicBusiness\Services\Migrator($this->db, MB_PLUGIN_DIR . '/install/migrations');
        $r = $m->migrate();
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertContains('mh_plugin_meta', $this->tables());
    }
}
