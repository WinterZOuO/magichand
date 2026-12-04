<?php
/**
 * PHPUnit bootstrap for the MagicBusiness plugin tests.
 *
 * Unit tests run against a STUB of AVideo's plugin base class (tests/stubs/avideo) so they need
 * no running AVideo and no database. Integration tests use a scratch MariaDB schema named
 * mh_test_<random> (created and dropped by the test, restricted DB account, see
 * deployment/db/initdb) and never touch the avideo / avideo_encoder databases.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

define('MB_TESTS_DIR', __DIR__);
define('MB_PLUGIN_DIR', dirname(__DIR__));
/** Path of the real AVideo tree (contract tests read it; may be absent when run elsewhere). */
define('MB_AVIDEO_ROOT', rtrim((string) (getenv('AVIDEO_ROOT') ?: '/var/www/html/AVideo'), '/'));

$GLOBALS['global'] = ['systemRootPath' => MB_TESTS_DIR . '/stubs/avideo/', 'webSiteRootURL' => 'https://localhost:8443/'];

require_once MB_PLUGIN_DIR . '/MagicBusiness.php';
require_once MB_TESTS_DIR . '/Integration/DbTestCase.php';
require_once MB_TESTS_DIR . '/Support/FixedClock.php';
require_once MB_TESTS_DIR . '/Integration/Phase1TestCase.php';
require_once MB_TESTS_DIR . '/Integration/CommerceTestCase.php';
require_once MB_TESTS_DIR . '/Integration/PortalTestCase.php';
