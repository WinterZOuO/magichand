<?php

use PHPUnit\Framework\TestCase;

/**
 * Verifies the AVideo extension points MagicBusiness relies on against the REAL source of the
 * installed AVideo release (read as text, nothing is executed). If an AVideo upgrade renames or
 * removes one of them, this test fails before Phase 1 code silently stops being called.
 *
 * Skipped when the AVideo tree is not available (e.g. tests run outside the container).
 */
final class AvideoContractTest extends TestCase
{
    private function source(string $relative): string
    {
        $file = MB_AVIDEO_ROOT . '/' . $relative;
        if (!is_file($file)) {
            $this->markTestSkipped("AVideo source not found: {$file}");
        }
        return (string) file_get_contents($file);
    }

    /** @return array<string,int> method name => number of declared parameters */
    private function methodsOf(string $source): array
    {
        preg_match_all('/function\s+(\w+)\s*\(([^)]*)\)/', $source, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $row) {
            $params = trim($row[2]);
            $out[$row[1]] = $params === '' ? 0 : substr_count($params, '$');
        }
        return $out;
    }

    public function testPluginAbstractDeclaresTheHooksWeOverride(): void
    {
        $base = $this->methodsOf($this->source('plugin/Plugin.abstract.php'));
        $mine = $this->methodsOf((string) file_get_contents(MB_PLUGIN_DIR . '/MagicBusiness.php'));
        $overrides = ['getUUID', 'getName', 'getDescription', 'getPluginVersion', 'updateScript', 'getTags',
            'getPluginDependencies', 'getEmptyDataObject', 'getPluginMenu', 'userCanWatchVideo',
            'xsendfilePreVideoPlay', 'userCanUpload', 'onUserSignup', 'onEncoderNotifyIsDone', 'executeEveryMinute',
            'getHeadCode', 'getFooterCode'];
        foreach ($overrides as $name) {
            $this->assertArrayHasKey($name, $base, "PluginAbstract::{$name}() no longer exists in AVideo");
            $this->assertArrayHasKey($name, $mine, "MagicBusiness::{$name}() missing");
            $this->assertSame($base[$name], $mine[$name], "parameter count of {$name}() differs from PluginAbstract");
        }
    }

    public function testAbstractMethodsAreExactlyWhatTheStubAssumes(): void
    {
        $src = $this->source('plugin/Plugin.abstract.php');
        preg_match_all('/abstract\s+function\s+(\w+)/', $src, $m);
        $found = $m[1];
        sort($found);
        $this->assertSame(['getDescription', 'getName', 'getUUID'], $found);
    }

    public function testPlaybackHookAggregatorContract(): void
    {
        $src = $this->source('plugin/AVideoPlugin.php');
        $this->assertStringContainsString('public static function userCanWatchVideo($users_id, $videos_id)', $src);
        $this->assertStringContainsString('$can = $p->userCanWatchVideo($users_id, $videos_id);', $src);
        $this->assertStringContainsString('public static function xsendfilePreVideoPlay()', $src);
        $this->assertStringContainsString('$p->xsendfilePreVideoPlay()', $src);
        $this->assertStringContainsString('public static function updatePlugin($name)', $src);
    }

    public function testMinuteSchedulerContract(): void
    {
        $this->assertStringContainsString('public static function executeEveryMinute()', $this->source('plugin/AVideoPlugin.php'));
        $this->assertStringContainsString('AVideoPlugin::executeEveryMinute()', $this->source('plugin/Scheduler/run.php'));
    }

    public function testPortalIntegrationPointsExist(): void
    {
        // The portals purge AVideo's per-session playback verdict cache after a purchase, send buyers to the stock player page
        // and send referred visitors to the stock sign-up page.
        $this->assertStringContainsString('public static function deleteSessionCache($name)', $this->source('objects/Object.php'));
        $this->assertNotSame('', $this->source('view/modeYoutube.php'));
        $this->assertStringContainsString('^signUp$ view/userSignUp.php', $this->source('.htaccess'));
        $this->assertStringContainsString('"userCanWatchVideo($users_id, $videos_id)"', $this->source('plugin/AVideoPlugin.php'), 'name of the cached verdict that the portals purge');
    }

    public function testDirectMediaEntryPointsStillCallTheXsendfileHook(): void
    {
        $this->assertStringContainsString('AVideoPlugin::xsendfilePreVideoPlay()', $this->source('view/xsendfile.php'));
        $this->assertStringContainsString('AVideoPlugin::xsendfilePreVideoPlay()', $this->source('view/hls.php'));
        $htaccess = $this->source('.htaccess');
        $this->assertStringContainsString('view/xsendfile.php?file=$2&folder=$1', $htaccess);
        $this->assertStringContainsString('view/hls.php?videoDirectory=$1', $htaccess);
    }

    public function testPluginLoaderNamingConvention(): void
    {
        $src = $this->source('plugin/AVideoPlugin.php');
        $this->assertStringContainsString('plugin/{$name}/{$name}.php', $src);
        $this->assertStringContainsString('$p = new {$name}();', $src);
    }

    public function testApiDispatchConvention(): void
    {
        $src = $this->source('plugin/API/API.php');
        $this->assertStringContainsString('API_get_{$parameters[\'APIName\']}', $src);
        $this->assertStringContainsString('API_set_{$parameters[\'APIName\']}', $src);
        $this->assertStringContainsString('class ApiObject', $src);
    }

    public function testPluginUiHelpersExist(): void
    {
        $src = $this->source('objects/plugin.php');
        foreach (['$FREE', '$MONETIZATION', '$UNDERDEVELOPMENT'] as $tag) {
            $this->assertStringContainsString('public static ' . $tag, $src);
        }
        $this->assertStringContainsString('class PluginDependency', $src);
    }

    public function testStubMatchesRealBaseConstructorShapes(): void
    {
        $src = $this->source('objects/plugin.php');
        $this->assertMatchesRegularExpression('/class PluginDependency.*?function __construct\(\$pluginName, \$reason = \'\', \$required = true\)/s', $src);
        $api = $this->source('plugin/API/API.php');
        $this->assertStringContainsString('public function __construct($message = "api not started or not found", $error = true, $response = [])', $api);
    }

    public function testBrandingHooksAndMarkupWeStyleStillExist(): void
    {
        // head and footer code: the two hooks that deliver the MagicHand stylesheet and footer without touching core
        $plugins = $this->source('plugin/AVideoPlugin.php');
        $this->assertStringContainsString('public static function getHeadCode()', $plugins);
        $this->assertStringContainsString('$str .= $p->getHeadCode();', $plugins);
        $this->assertStringContainsString('public static function getFooterCode()', $plugins);
        $this->assertStringContainsString('$str .= $p->getFooterCode();', $plugins);
        $this->assertStringContainsString('AVideoPlugin::getHeadCode()', $this->source('view/include/head.php'));

        $footer = $this->source('view/include/footer.php');
        $this->assertStringContainsString('AVideoPlugin::getFooterCode()', $footer);
        $this->assertStringContainsString('<div id="pluginFooterCode"', $footer);
        $this->assertStringContainsString('<footer style="<?php echo $advancedCustom->footerStyle; ?> display: none;" id="mainFooter">', $footer, 'theme.css hides #mainFooter (stock footer with the AVideo version)');
        $this->assertStringContainsString('Powered by AVideo', $footer);

        // the navbar logo and the sidebar markup the stylesheet and NavLinks rely on
        $this->assertStringContainsString('id="mainNavbarLogo"', $this->source('view/include/navbarMenuAndLogo.php'));
        $this->assertStringContainsString('AVideoPlugin::navBarButtons()', $this->source('view/include/navbarSidebar.php'));

        // the theme link of AVideo and the switch the stylesheet has to coexist with
        $this->assertStringContainsString('id="customCSS"', $this->source('view/include/head.php'));
    }

    public function testCoreTableWeNeverTouchExists(): void
    {
        // Sanity: the AVideo schema file defines core tables; our migrations must stay out of them.
        $schema = $this->source('install/database.sql');
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `users`', $schema);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `videos`', $schema);
    }
}
