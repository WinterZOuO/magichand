<?php
/**
 * CLI: housekeeping and checks of the MagicBusiness business layer, safe to run from cron at any time
 * (every step is idempotent). Exit code 0 = fine, 1 = a step failed or the reconciliation found a discrepancy.
 *
 *   php plugin/MagicBusiness/install/job.php minute      one pass of the minute job (maturity, order expiry, purge)
 *   php plugin/MagicBusiness/install/job.php maturity    only: pending earnings past their hold period become available
 *   php plugin/MagicBusiness/install/job.php expire      only: cancel unpaid orders older than the configured lifetime
 *   php plugin/MagicBusiness/install/job.php purge       only: delete expired rate-limit windows
 *   php plugin/MagicBusiness/install/job.php reconcile   run the ledger consistency checks and print the result
 *
 * Inside the Streamer container:
 *   docker compose exec streamer php plugin/MagicBusiness/install/job.php minute
 *
 * AVideo's own cron entry (plugin/Scheduler/run.php, every minute) already calls the same pass through the plugin's
 * executeEveryMinute() hook; this script is for manual runs, monitoring and deployments without the Scheduler.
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

use MagicBusiness\Services\Container;

$command = $argv[1] ?? '';
try {
    $c = Container::fromAvideo();
    switch ($command) {
        case 'minute':
            $r = $c->maintenance()->minute();
            echo json_encode($r, JSON_UNESCAPED_SLASHES) . PHP_EOL;
            exit($r['errors'] ? 1 : 0);

        case 'maturity':
            echo json_encode(['matured' => $c->maturity()->matureDue()]) . PHP_EOL;
            exit(0);

        case 'expire':
            echo json_encode(['expired' => $c->orders()->expirePending()]) . PHP_EOL;
            exit(0);

        case 'purge':
            echo json_encode(['purged' => $c->rateLimiter()->purge()]) . PHP_EOL;
            exit(0);

        case 'reconcile':
            $r = $c->reconciliation()->run();
            foreach ($r['checks'] as $check) {
                printf("  %-5s %s%s\n", $check['ok'] ? 'ok' : 'FAIL', $check['name'], $check['ok'] ? '' : ' - ' . ($check['detail'] ?? ''));
            }
            echo ($r['ok'] ? 'RECONCILIATION OK' : 'RECONCILIATION FAILED') . PHP_EOL;
            exit($r['ok'] ? 0 : 1);

        default:
            fwrite(STDERR, "usage: job.php minute|maturity|expire|purge|reconcile\n");
            exit(2);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'job failed: ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
