<?php
/**
 * GET plugin/MagicBusiness/Controllers/ref.php?code=ABCD2345
 * Referral link. Thin web entry point; logic and tests live in RefController.
 */
global $global;
if (!isset($global['systemRootPath'])) {
    require_once __DIR__ . '/../../../videos/configuration.php';
}
require_once $global['systemRootPath'] . 'plugin/AVideoPlugin.php';

if (!AVideoPlugin::loadPluginIfEnabled('MagicBusiness')) {
    http_response_code(404);
    exit;
}

use MagicBusiness\Controllers\RefController;
use MagicBusiness\Services\Container;

$result = RefController::handle(Container::fromAvideo(), $_GET['code'] ?? null, (string) ($_SERVER['REMOTE_ADDR'] ?? ''), (string) $global['webSiteRootURL'], time());
if ($result['cookie'] !== null) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strncmp((string) $global['webSiteRootURL'], 'https://', 8) === 0;
    setcookie($result['cookie']['name'], $result['cookie']['value'], [
        'expires' => $result['cookie']['expires'], 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax',
    ]);
}
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
header('Location: ' . str_replace(["\r", "\n"], '', $result['location']), true, 302);
