<?php
/**
 * CLI: apply (or check) the MagicHand look that lives in AVideo's own settings: site title, logo, favicon, a few plugin
 * options (see Services/Branding.php and docs/frontend/THEME.md). Idempotent: a second run changes nothing.
 *
 *   php plugin/MagicBusiness/install/branding.php apply      write what differs, report every item
 *   php plugin/MagicBusiness/install/branding.php check      write nothing; exit 1 when something differs or was skipped
 *   php plugin/MagicBusiness/install/branding.php theme-off  stop loading the MagicHand stylesheet and footer (stock AVideo look)
 *   php plugin/MagicBusiness/install/branding.php theme-on   load them again (the default)
 *
 * Run it inside the Streamer container as the web server user (so the files it writes belong to Apache):
 *   docker compose exec -u www-data streamer php plugin/MagicBusiness/install/branding.php apply
 * or, from the host, with the wrapper:  bash deployment/scripts/apply-branding.sh
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Command line only');
}
require __DIR__ . '/cli-env.php';

// AVideo reads the host name from the request; a CLI has none.
if (empty($_SERVER['HTTP_HOST'])) {
    $_SERVER['HTTP_HOST'] = (getenv('PUBLIC_HOST') ?: 'localhost') . ':' . (getenv('PUBLIC_HTTPS_PORT') ?: '8443');
}
require_once __DIR__ . '/../../../videos/configuration.php';
global $global;
require_once $global['systemRootPath'] . 'plugin/AVideoPlugin.php';
if (!AVideoPlugin::loadPlugin('MagicBusiness')) {
    fwrite(STDERR, "MagicBusiness plugin files not found\n");
    exit(2);
}

use MagicBusiness\Services\AvideoBrandingStore;
use MagicBusiness\Services\Branding;
use MagicBusiness\Services\Db;
use MagicBusiness\Services\StatusService;

$command = $argv[1] ?? 'apply';
if (!in_array($command, ['apply', 'check', 'theme-on', 'theme-off'], true)) {
    fwrite(STDERR, "usage: branding.php apply|check|theme-on|theme-off\n");
    exit(2);
}

try {
    $store = new AvideoBrandingStore(new Db(StatusService::db()), (string) $global['systemRootPath']);
    if ($command === 'theme-on' || $command === 'theme-off') {
        // The kill switch is the plugin option the admin screen shows as "MagicHand look" (MagicBusiness.themeEnabled).
        $store->setOptionValue('MagicBusiness', 'themeEnabled', $command === 'theme-on');
        $store->flushCaches();
        printf("themeEnabled=%s\n", var_export($store->optionValue('MagicBusiness', 'themeEnabled'), true));
        exit(0);
    }
    $report = Branding::run($store, MAGICBUSINESS_DIR . '/assets/brand', $command === 'apply');
} catch (\Throwable $e) {
    fwrite(STDERR, 'branding failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

foreach ($report as $row) {
    printf("  %-8s %-44s %s\n", $row['group'], $row['name'], $row['status']);
}
$changes = Branding::changes($report);
$skipped = Branding::skipped($report);
printf("branding %s: %d change(s), %d skipped%s\n", $command, $changes, $skipped, $command === 'check' ? ($changes || $skipped ? ' - NOT in the planned state' : ' - in the planned state') : '');
exit($command === 'check' ? ($changes || $skipped ? 1 : 0) : ($skipped ? 1 : 0));
