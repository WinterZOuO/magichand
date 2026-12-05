<?php

use MagicBusiness\Services\Branding;
use MagicBusiness\Services\Theme;
use MagicBusiness\Services\BrandingStore;
use PHPUnit\Framework\TestCase;

/** In-memory AVideo: the `configurations` row, plugin options and files below the AVideo root. */
final class InMemoryBrandingStore implements BrandingStore
{
    /** @var array<string,?string> */
    public $config = ['webSiteTitle' => 'AVideo', 'logo' => null, 'description' => null];
    /** @var array<string,array<string,mixed>> plugin => option => value */
    public $plugins = [];
    /** @var array<string,string> relative path => sha1 */
    public $files = [];
    /** @var list<string> every write, in order */
    public $writes = [];
    public $pwaRuns = 0;
    public $flushes = 0;

    /** A stock installation: every planned option holds a value that differs from the plan. */
    public static function stock(): self
    {
        $s = new self();
        foreach (Branding::options() as $plugin => $options) {
            foreach ($options as $option => [$value, $mode, $stockValues]) {
                if ($stockValues) {
                    $s->plugins[$plugin][$option] = $stockValues[0];
                } elseif (is_bool($value)) {
                    $s->plugins[$plugin][$option] = !$value;
                } elseif (is_int($value)) {
                    $s->plugins[$plugin][$option] = $value + 10;
                } else {
                    $s->plugins[$plugin][$option] = 'stock';
                }
            }
        }
        return $s;
    }

    public function configValue(string $column): ?string
    {
        return $this->config[$column] ?? null;
    }

    public function setConfigValue(string $column, string $value): void
    {
        $this->writes[] = "config:$column";
        $this->config[$column] = $value;
    }

    public function pluginAvailable(string $plugin): bool
    {
        return isset($this->plugins[$plugin]);
    }

    public function optionValue(string $plugin, string $option)
    {
        return $this->plugins[$plugin][$option] ?? null;
    }

    public function setOptionValue(string $plugin, string $option, $value): void
    {
        $this->writes[] = "option:$plugin.$option";
        $this->plugins[$plugin][$option] = $value;
    }

    public function fileHash(string $relativePath): ?string
    {
        return $this->files[$relativePath] ?? null;
    }

    public function putFile(string $relativePath, string $sourceFile): void
    {
        $this->writes[] = "file:$relativePath";
        $this->files[$relativePath] = (string) sha1_file($sourceFile);
    }

    public function regeneratePwaIcons(): void
    {
        $this->pwaRuns++;
    }

    public function flushCaches(): void
    {
        $this->flushes++;
    }
}

/**
 * The apply step of the branding (Services/Branding.php): complete, idempotent, never overwrites owner edits,
 * writes nothing in check mode, and only names settings that really exist in AVideo v29.10.0.
 */
final class BrandingTest extends TestCase
{
    /** @var string */
    private $brandDir;

    protected function setUp(): void
    {
        $this->brandDir = sys_get_temp_dir() . '/mh-brand-' . bin2hex(random_bytes(4));
        mkdir($this->brandDir);
        foreach (Branding::files() as [, $source]) {
            file_put_contents($this->brandDir . '/' . $source, 'content of ' . $source);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->brandDir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->brandDir);
    }

    public function testFirstRunAppliesEverythingAndASecondRunChangesNothing(): void
    {
        $store = InMemoryBrandingStore::stock();
        $first = Branding::run($store, $this->brandDir);
        $this->assertGreaterThan(10, Branding::changes($first));
        $this->assertSame(0, Branding::skipped($first));
        $this->assertSame('MagicHand', $store->config['webSiteTitle']);
        $this->assertSame('videos/userPhoto/logo.png', $store->config['logo']);
        $this->assertFalse($store->plugins['Gallery']['allowSwitchTheme']);
        $this->assertSame(4, $store->plugins['Gallery']['screenColsLarge']);
        $this->assertTrue($store->plugins['CustomizeAdvanced']['disableAboutLeftMenu']);
        $this->assertSame('#1E1440', $store->plugins['MobileManager']['pwa_background_color']);
        $this->assertSame('', $store->plugins['MobileManager']['playStoreApp']);
        $this->assertArrayHasKey('videos/userPhoto/logo.png', $store->files);
        $this->assertArrayHasKey('videos/favicon.png', $store->files);
        $this->assertArrayHasKey('videos/favicon.ico', $store->files);

        $writesAfterFirst = count($store->writes);
        $second = Branding::run($store, $this->brandDir);
        $this->assertSame(0, Branding::changes($second), 'applying twice must change nothing');
        $this->assertCount($writesAfterFirst, $store->writes, 'and write nothing');
        foreach ($second as $row) {
            $this->assertContains($row['status'], [Branding::STATUS_UNCHANGED, Branding::STATUS_KEPT], $row['name']);
        }
    }

    public function testCheckModeWritesNothingAndReportsWhatWouldChange(): void
    {
        $store = InMemoryBrandingStore::stock();
        $report = Branding::run($store, $this->brandDir, false);
        $this->assertSame([], $store->writes);
        $this->assertSame(0, $store->pwaRuns + $store->flushes);
        $this->assertGreaterThan(10, Branding::changes($report));
        foreach ($report as $row) {
            $this->assertNotSame(Branding::STATUS_CHANGED, $row['status'], 'check mode must say "would change", never "changed"');
        }
    }

    public function testEnforcedSettingsAreRestoredButOnlyThose(): void
    {
        $store = InMemoryBrandingStore::stock();
        Branding::run($store, $this->brandDir);
        $store->plugins['Gallery']['allowSwitchTheme'] = true;
        $store->config['webSiteTitle'] = 'Something else';
        $report = Branding::run($store, $this->brandDir);
        $this->assertSame(2, Branding::changes($report));
        $this->assertFalse($store->plugins['Gallery']['allowSwitchTheme']);
        $this->assertSame('MagicHand', $store->config['webSiteTitle']);
    }

    public function testOwnerEditsOfSeedValuesAreNeverOverwritten(): void
    {
        $store = InMemoryBrandingStore::stock();
        Branding::run($store, $this->brandDir);
        $store->config['description'] = 'Our own description';
        $store->plugins['CustomizeAdvanced']['keywords'] = 'our, own, keywords';
        $report = Branding::run($store, $this->brandDir);
        $this->assertSame(0, Branding::changes($report));
        $this->assertSame('Our own description', $store->config['description']);
        $this->assertSame('our, own, keywords', $store->plugins['CustomizeAdvanced']['keywords']);
        $statuses = array_column($report, 'status', 'name');
        $this->assertSame(Branding::STATUS_KEPT, $statuses['description']);
        $this->assertSame(Branding::STATUS_KEPT, $statuses['CustomizeAdvanced.keywords']);
    }

    public function testSeedValuesAreWrittenWhileEmptyOrStillAvideoStockText(): void
    {
        $store = InMemoryBrandingStore::stock();
        $store->config['description'] = '   ';
        Branding::run($store, $this->brandDir);
        $this->assertSame('Magic tutorials from professional magicians.', $store->config['description']);
        $this->assertStringContainsString('magic tutorials', $store->plugins['CustomizeAdvanced']['keywords']);
        $this->assertSame('', $store->plugins['CustomizeAdvanced']['twitter_site'], 'the stock "@localhost" is replaced');
    }

    public function testMissingPluginOrOptionIsReportedNotInvented(): void
    {
        $store = InMemoryBrandingStore::stock();
        unset($store->plugins['MobileManager'], $store->plugins['Gallery']['screenColsLarge']);
        $report = Branding::run($store, $this->brandDir);
        $this->assertGreaterThanOrEqual(4, Branding::skipped($report));
        $this->assertArrayNotHasKey('MobileManager', $store->plugins, 'a plugin that is not installed is not created');
        $this->assertArrayNotHasKey('screenColsLarge', $store->plugins['Gallery'], 'an option AVideo does not have is not created');
    }

    public function testMissingBrandFileIsSkippedWithoutFailing(): void
    {
        unlink($this->brandDir . '/favicon.ico');
        $store = InMemoryBrandingStore::stock();
        $report = Branding::run($store, $this->brandDir);
        $this->assertSame(1, Branding::skipped($report));
        $this->assertArrayNotHasKey('videos/favicon.ico', $store->files);
    }

    public function testPwaIconsAndCachesAreRefreshedOnlyWhenNeeded(): void
    {
        $store = InMemoryBrandingStore::stock();
        Branding::run($store, $this->brandDir);
        $this->assertSame(1, $store->pwaRuns, 'a new favicon regenerates the PWA icons once');
        $this->assertSame(1, $store->flushes);

        Branding::run($store, $this->brandDir);
        $this->assertSame(1, $store->pwaRuns, 'no change, no regeneration');
        $this->assertSame(1, $store->flushes, 'no change, no cache flush');

        $store->plugins['Gallery']['Shorts'] = true;
        Branding::run($store, $this->brandDir);
        $this->assertSame(1, $store->pwaRuns, 'an option change does not rebuild icons');
        $this->assertSame(2, $store->flushes);

        file_put_contents($this->brandDir . '/favicon.png', 'a different icon');
        Branding::run($store, $this->brandDir);
        $this->assertSame(2, $store->pwaRuns, 'a changed favicon file rebuilds the icons');
    }

    public function testThePlanTouchesOnlyWhatItDocuments(): void
    {
        // The plan is the whole contract with the admin screens: these are the only plugins, columns and files it may write.
        $this->assertSame(['CustomizeAdvanced', 'Gallery', 'MobileManager'], array_keys(Branding::options()));
        $this->assertSame(['webSiteTitle', 'logo', 'description'], array_keys(Branding::config()));
        $this->assertSame(['videos/userPhoto/logo.png', 'videos/favicon.png', 'videos/favicon.ico'], array_column(Branding::files(), 0));
        foreach (Branding::files() as [$target]) {
            $this->assertMatchesRegularExpression('#^videos/[A-Za-z0-9_./-]+$#', $target);
            $this->assertStringNotContainsString('..', $target);
        }
        foreach (Branding::options() as $plugin => $options) {
            foreach ($options as $option => $spec) {
                $this->assertContains($spec[1], ['enforce', 'seed'], "$plugin.$option mode");
                $this->assertNotSame('', trim($spec[3]), "$plugin.$option needs a documented purpose");
            }
        }
    }

    public function testEveryPlannedOptionExistsInTheRealAvideoSource(): void
    {
        $sources = [
            'CustomizeAdvanced' => 'plugin/CustomizeAdvanced/CustomizeAdvanced.php',
            'Gallery' => 'plugin/Gallery/Gallery.php',
            'MobileManager' => 'plugin/MobileManager/MobileManager.php',
        ];
        foreach (Branding::options() as $plugin => $options) {
            $file = MB_AVIDEO_ROOT . '/' . $sources[$plugin];
            if (!is_file($file)) {
                $this->markTestSkipped("AVideo source not found: $file");
            }
            $src = (string) file_get_contents($file);
            foreach (array_keys($options) as $option) {
                $this->assertMatchesRegularExpression('/\$obj->' . preg_quote($option, '/') . '\s*=/', $src, "$plugin option $option no longer exists in AVideo");
            }
        }
        $conf = MB_AVIDEO_ROOT . '/objects/configuration.php';
        if (is_file($conf)) {
            $src = (string) file_get_contents($conf);
            $this->assertStringContainsString('function getLogo(', $src);
            $this->assertStringContainsString('videos/favicon.png', $src, 'AVideo reads the favicon from videos/favicon.png');
            $this->assertStringContainsString('videos/favicon.ico', $src, 'AVideo reads the favicon from videos/favicon.ico');
        }
    }

    public function testBrandAssetsShippedWithThePluginAreValidImages(): void
    {
        $dir = MB_PLUGIN_DIR . '/assets/brand';
        foreach (Branding::files() as [, $source]) {
            $file = $dir . '/' . $source;
            $this->assertFileExists($file, 'run deployment/scripts/build-brand-assets.sh');
            $bytes = (string) file_get_contents($file);
            if (substr($source, -4) === '.png') {
                $this->assertSame("\x89PNG\r\n\x1a\n", substr($bytes, 0, 8), $source . ' must be a PNG');
            } else {
                $this->assertSame("\x00\x00\x01\x00", substr($bytes, 0, 4), $source . ' must be an ICO');
            }
            $this->assertLessThan(200 * 1024, strlen($bytes), $source . ' is unreasonably large');
        }
        // the footer's logo (Theme::FOOTER_LOGO) is shipped with the plugin, not copied into AVideo
        $footerLogo = MB_PLUGIN_DIR . '/' . substr(Theme::FOOTER_LOGO, strlen('plugin/MagicBusiness/'));
        $this->assertFileExists($footerLogo);
        $this->assertSame("\x89PNG\r\n\x1a\n", substr((string) file_get_contents($footerLogo), 0, 8), 'the footer logo must be a PNG');
    }
}
