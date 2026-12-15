<?php

use MagicBusiness\Services\Environment;
use MagicBusiness\Services\Hooks;
use MagicBusiness\Services\Logger;
use PHPUnit\Framework\TestCase;

/** Test double: a denied media request ends in an exception instead of exit. */
final class TerminatingPlugin extends MagicBusiness
{
    protected function terminate(): void
    {
        throw new RuntimeException('request terminated');
    }
}

/**
 * The plugin class against the AVideo plugin contract (stubbed base class here; the stub itself
 * is verified against the real AVideo source by AvideoContractTest).
 */
final class PluginContractTest extends TestCase
{
    /** @var MagicBusiness */
    private $plugin;

    protected function setUp(): void
    {
        PluginAbstract::$testStoredData = [];
        $this->plugin = new MagicBusiness();
        Logger::setSink(static function (): void {
        });
    }

    protected function tearDown(): void
    {
        Logger::setSink(null);
        putenv('MH_DEV_PLAYBACK_PROBE');
        putenv('MH_ENV');
        Environment::forgetReported();
        unset($_GET['file'], $_GET['folder']);
    }

    public function testIdentity(): void
    {
        $this->assertSame('MagicBusiness', $this->plugin->getName());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $this->plugin->getUUID());
        $this->assertNotEmpty($this->plugin->getDescription());
        // AVideoPlugin::loadPlugin() derives the class/file name from the directory name
        $this->assertSame(basename(MB_PLUGIN_DIR), $this->plugin->getName());
        $this->assertFileExists(MB_PLUGIN_DIR . '/' . $this->plugin->getName() . '.php');
    }

    public function testVersionComesFromVersionJsonAndIsConsistent(): void
    {
        $json = json_decode((string) file_get_contents(MB_PLUGIN_DIR . '/version.json'), true);
        $this->assertIsArray($json);
        $this->assertSame($json['version'], $this->plugin->getPluginVersion());
        $this->assertSame($json['uuid'], $this->plugin->getUUID(), 'version.json uuid must equal the plugin UUID');
        $this->assertSame($json['name'], $this->plugin->getName());
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $json['version']);
    }

    public function testConfigurationObjectShapeAndDefaults(): void
    {
        $cfg = $this->plugin->getEmptyDataObject();
        $this->assertIsObject($cfg);
        $this->assertSame('warning', $cfg->logLevel->value);
        $this->assertContains('debug', $cfg->logLevel->type);
        $this->assertSame('off', $cfg->playbackProbeMode->value, 'the playback probe must be inert by default');
        $this->assertSame('', $cfg->playbackProbeVideoIds);
        $this->assertSame('', $cfg->playbackProbeUserIds);
    }

    public function testNoSecretIsStoredInTheConfiguration(): void
    {
        $json = json_encode($this->plugin->getEmptyDataObject());
        $this->assertDoesNotMatchRegularExpression('/pass|secret|token|apikey|api_key/i', (string) $json);
    }

    public function testPlaybackHooksFailClosedWithoutADatabase(): void
    {
        // No AVideo connection exists in the unit test environment: the Entitlement Service cannot decide, so the answer is "deny".
        $this->assertSame(-1, $this->plugin->userCanWatchVideo(1, 1));
        $this->assertSame(-1, $this->plugin->userCanWatchVideo(0, 99));
    }

    public function testFileHookFailsClosedAndTerminatesTheRequest(): void
    {
        $plugin = new TerminatingPlugin();
        $_GET['file'] = 'video_x_SD.mp4';
        $this->expectOutputString('Forbidden');
        try {
            $plugin->xsendfilePreVideoPlay();
            $this->fail('the request must be terminated');
        } catch (RuntimeException $e) {
            $this->assertSame('request terminated', $e->getMessage());
        }
    }

    public function testOtherHooksDoNotBreakAvideoWhenTheDatabaseIsMissing(): void
    {
        $this->assertSame(0, $this->plugin->userCanUpload(5), 'no opinion: AVideo decides');
        $this->assertNull($this->plugin->onUserSignup(5));
        $this->assertFalse($this->plugin->onEncoderNotifyIsDone(5));
    }

    public function testProbeSettingsRequireTheEnvironmentFlag(): void
    {
        $cfg = ['mode' => 'deny', 'videoIds' => '42', 'userIds' => ''];
        $this->assertSame([], Hooks::probeSettings($cfg, null, 'development'), 'flag unset');
        $this->assertSame([], Hooks::probeSettings($cfg, '0', 'development'));
        $this->assertSame([], Hooks::probeSettings($cfg, 'true', 'development'), 'only the exact value 1 enables the probe');
        $this->assertSame([], Hooks::probeSettings(['mode' => 'off', 'videoIds' => '42'], '1', 'development'), 'mode off');
        $this->assertSame([], Hooks::probeSettings([], '1', 'development'));
        $this->assertSame($cfg, Hooks::probeSettings($cfg, '1', 'development'));
        // the matrix with the MH_ENV marker (production, typos, no marker) is in DevFeatureGuardTest
    }

    public function testProbeIsDrivenByConfigurationOnlyWhenTheFlagIsSet(): void
    {
        $deny = new stdClass();
        $deny->value = 'deny';
        PluginAbstract::$testStoredData = ['playbackProbeMode' => $deny, 'playbackProbeVideoIds' => '42'];
        putenv('MH_ENV=development');
        putenv('MH_DEV_PLAYBACK_PROBE=1');
        $this->assertSame(-1, $this->plugin->userCanWatchVideo(1, 42));
        $grant = new stdClass();
        $grant->value = 'grant';
        PluginAbstract::$testStoredData = ['playbackProbeMode' => $grant, 'playbackProbeVideoIds' => '42', 'playbackProbeUserIds' => '7'];
        $this->assertSame(1, $this->plugin->userCanWatchVideo(7, 42), 'the probe can approve a listed video for a listed user');
        putenv('MH_DEV_PLAYBACK_PROBE=0');
        $this->assertSame(-1, $this->plugin->userCanWatchVideo(7, 42), 'without the flag the probe is ignored and the (unavailable) Entitlement Service denies');
    }

    /** Review fix A1: with the flag on but no MH_ENV=development (production, unset, a typo) the probe does not exist. */
    public function testProbeIsRefusedWithoutTheDevelopmentMarkerEvenWhenTheFlagIsSet(): void
    {
        $grant = new stdClass();
        $grant->value = 'grant';
        PluginAbstract::$testStoredData = ['playbackProbeMode' => $grant, 'playbackProbeVideoIds' => '42', 'playbackProbeUserIds' => '7'];
        putenv('MH_DEV_PLAYBACK_PROBE=1');
        foreach ([null, '', 'production', 'Development', 'staging'] as $marker) {
            $marker === null ? putenv('MH_ENV') : putenv('MH_ENV=' . $marker);
            $this->assertSame(-1, $this->plugin->userCanWatchVideo(7, 42), 'MH_ENV=' . var_export($marker, true) . ': the probe must not grant');
        }
        putenv('MH_ENV=development');
        $this->assertSame(1, $this->plugin->userCanWatchVideo(7, 42), 'the same configuration works in development');
    }

    public function testAdminMenuAndDependencies(): void
    {
        $this->assertStringContainsString('plugin/MagicBusiness/', $this->plugin->getPluginMenu());
        $deps = $this->plugin->getPluginDependencies();
        $this->assertSame('API', $deps[0]->pluginName);
        $this->assertFalse($deps[0]->required);
    }

    public function testApiEndpointMethodFollowsAvideoNamingConvention(): void
    {
        // plugin/API/API.php::get() calls {APIPlugin}::API_get_{APIName}($parameters)
        $m = new ReflectionMethod('MagicBusiness', 'API_get_status');
        $this->assertTrue($m->isStatic());
        $this->assertTrue($m->isPublic());
        $this->assertSame(1, $m->getNumberOfParameters());
    }

    public function testOptionValueHelperAcceptsBothConfigShapes(): void
    {
        $o = new stdClass();
        $o->value = 'x';
        $this->assertSame('x', MagicBusiness::optionValue($o));
        $this->assertSame('y', MagicBusiness::optionValue('y'));
        $this->assertSame('d', MagicBusiness::optionValue(null, 'd'));
        $this->assertSame('d', MagicBusiness::optionValue([1], 'd'));
    }
}
