<?php
/**
 * POST plugin/MagicBusiness/Controllers/webhook.json.php?provider=simulator|stripe|paypal
 * Payment-provider webhook receiver. Thin web entry point; logic and tests live in WebhookController.
 *
 * No session, no cookies, no CSRF: the sender is authenticated by the signature of the raw body (verified by the provider
 * adapter before anything is read from it). Browser redirects never settle an order; only a verified event does.
 */
global $global;
if (!isset($global['systemRootPath'])) {
    require_once __DIR__ . '/../../../videos/configuration.php';
}
require_once $global['systemRootPath'] . 'plugin/AVideoPlugin.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!AVideoPlugin::loadPluginIfEnabled('MagicBusiness')) {
    http_response_code(404);
    die(json_encode(['error' => true, 'code' => 'not_found', 'message' => 'MagicBusiness plugin is not enabled']));
}

use MagicBusiness\Controllers\WebhookController;
use MagicBusiness\Services\Container;

$limit = WebhookController::MAX_BODY_BYTES + 1;
$raw = (string) file_get_contents('php://input', false, null, 0, $limit);
$headers = [];
foreach ($_SERVER as $key => $value) {
    if (strncmp($key, 'HTTP_', 5) === 0) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
    }
}
$provider = is_string($_GET['provider'] ?? null) ? (string) $_GET['provider'] : '';

$response = WebhookController::handle(Container::fromAvideo(), (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $provider, $raw, $headers, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
foreach ($response['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
http_response_code($response['status']);
echo json_encode($response['body'], JSON_UNESCAPED_SLASHES);
