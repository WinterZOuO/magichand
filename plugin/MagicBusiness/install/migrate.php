<?php
/**
 * CLI: apply / inspect / roll back MagicBusiness migrations using AVideo's DB connection.
 *
 *   php plugin/MagicBusiness/install/migrate.php status
 *   php plugin/MagicBusiness/install/migrate.php up
 *   php plugin/MagicBusiness/install/migrate.php down [steps]
 *
 * Run it inside the streamer container:
 *   docker compose exec streamer php plugin/MagicBusiness/install/migrate.php status
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Command line only');
}

require __DIR__ . '/cli-env.php';
require_once __DIR__ . '/../../../videos/configuration.php';
global $global;
require_once $global['systemRootPath'] . 'plugin/AVideoPlugin.php';
if (!AVideoPlugin::loadPlugin('MagicBusiness')) {
    fwrite(STDERR, "MagicBusiness plugin files not found\n");
    exit(2);
}

use MagicBusiness\Services\StatusService;

$command = $argv[1] ?? 'status';
$migrator = StatusService::migrator();

switch ($command) {
    case 'status':
        $s = $migrator->status();
        echo 'migrations table: ' . ($s['table_exists'] ? 'present' : 'MISSING') . PHP_EOL;
        foreach ($s['applied'] as $r) {
            printf("  applied  %04d %s (%s UTC, %d ms)\n", $r['version'], $r['name'], $r['applied_at'], $r['execution_ms']);
        }
        foreach ($s['pending'] as $v => $m) {
            printf("  PENDING  %04d %s\n", $v, $m['name']);
        }
        foreach ($s['drift'] as $v => $d) {
            printf("  DRIFT    %04d %s (file changed after it was applied)\n", $v, $d['name']);
        }
        foreach ($s['unknown'] as $v => $r) {
            printf("  UNKNOWN  %04d %s (applied but file missing)\n", $v, $r['name']);
        }
        exit($s['drift'] ? 1 : 0);

    case 'up':
        $r = $migrator->migrate();
        echo $r['ok'] ? 'ok, applied: ' . ($r['applied'] ? implode(',', $r['applied']) : 'none (up to date)') . PHP_EOL : 'FAILED: ' . $r['error'] . PHP_EOL;
        exit($r['ok'] ? 0 : 1);

    case 'down':
        $r = $migrator->rollback(max(1, (int) ($argv[2] ?? 1)));
        echo $r['ok'] ? 'ok, reverted: ' . implode(',', $r['reverted']) . PHP_EOL : 'FAILED: ' . $r['error'] . PHP_EOL;
        exit($r['ok'] ? 0 : 1);

    default:
        fwrite(STDERR, "usage: migrate.php status|up|down [steps]\n");
        exit(2);
}
