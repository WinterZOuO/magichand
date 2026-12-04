<?php
/**
 * POST plugin/MagicBusiness/Controllers/migrate.json.php
 * Applies pending MagicBusiness migrations. Thin web entry point; logic in MigrationsController.
 * Server-side checks (all must pass): enabled plugin, administrator session, POST,
 * same-origin Origin header, session-bound CSRF token (Services/Csrf.php).
 */
global $global, $config;
if (!isset($global['systemRootPath'])) {
    require_once __DIR__ . '/../../../videos/configuration.php';
}
require_once $global['systemRootPath'] . 'objects/user.php';
require_once $global['systemRootPath'] . 'plugin/AVideoPlugin.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$plugin = AVideoPlugin::loadPluginIfEnabled('MagicBusiness');
if (!$plugin) {
    http_response_code(404);
    die(json_encode(['error' => true, 'msg' => 'MagicBusiness plugin is not enabled']));
}

use MagicBusiness\Services\Csrf;

$secret = Csrf::keyFor((string) ($global['saltV2'] ?? $global['salt'] ?? ''));
$csrfOk = Csrf::originMatches($_SERVER['HTTP_ORIGIN'] ?? null, $global['webSiteRootURL'])
    && Csrf::verify((string) ($_POST['csrf'] ?? ''), (int) User::getId(), session_id(), $secret);

$response = \MagicBusiness\Controllers\MigrationsController::handle(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    User::isAdmin(),
    $csrfOk
);
http_response_code($response['status']);
echo json_encode($response['body']);
