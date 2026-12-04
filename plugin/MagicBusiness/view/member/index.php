<?php
/**
 * MagicHand member portal: plugin/MagicBusiness/view/member/index.php?section=...  (the parameter is NOT called "page": AVideo rewrites it)
 * Thin front controller: starts AVideo, then hands over to Controllers/Portal/Runner. Every check (sign-in, role, CSRF,
 * rate limits, ownership) happens server-side in the portal class; nothing is decided here.
 */
global $global;
if (!isset($global['systemRootPath'])) {
    require_once __DIR__ . '/../../../../videos/configuration.php';
}
require_once $global['systemRootPath'] . 'objects/user.php';
require_once $global['systemRootPath'] . 'plugin/AVideoPlugin.php';

if (!AVideoPlugin::loadPluginIfEnabled('MagicBusiness')) {
    http_response_code(404);
    exit;
}

\MagicBusiness\Controllers\Portal\Runner::run('member');
