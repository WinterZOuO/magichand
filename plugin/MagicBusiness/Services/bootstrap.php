<?php
/**
 * MagicBusiness class autoloader.
 *
 * AVideo has no autoloader for plugins (plugin/AVideoPlugin.php::loadPlugin() only
 * require_once()s plugin/<Name>/<Name>.php). Classes of this plugin live in the
 * namespace MagicBusiness\<Dir>\<Class> and are loaded from <plugin dir>/<Dir>/<Class>.php.
 * The only global class is MagicBusiness itself (AVideo instantiates it by name).
 */

if (!defined('MAGICBUSINESS_DIR')) {
    define('MAGICBUSINESS_DIR', dirname(__DIR__));
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'MagicBusiness\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    // Only these directories hold classes; anything else is ignored (no path traversal via class names).
    if (!preg_match('/^(Services|Models|Controllers|API|Objects)\\\\[A-Za-z0-9_\\\\]+$/', $relative)) {
        return;
    }
    $file = MAGICBUSINESS_DIR . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
