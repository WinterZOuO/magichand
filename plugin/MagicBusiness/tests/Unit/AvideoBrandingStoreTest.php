<?php

use MagicBusiness\Services\AvideoBrandingStore;
use MagicBusiness\Services\Branding;
use MagicBusiness\Services\Db;
use PHPUnit\Framework\TestCase;

/**
 * A plugin object that behaves like AVideo's PluginAbstract in the one respect that matters here: getDataObject() is cached per
 * request (PluginAbstract::$dataObject) and setDataObject() writes to the "database" without refreshing that cache.
 */
final class CachingAvideoPluginDouble
{
    /** @var array<string,mixed>|null what getDataObject() hands out once it has read the database */
    private $requestCache = null;
    /** @var array<string,mixed> plugins.object_data */
    public $database;
    public $writes = 0;

    public function __construct(array $database)
    {
        $this->database = $database;
    }

    public function getDataObject()
    {
        if ($this->requestCache === null) {
            $this->requestCache = $this->database;
        }
        return (object) $this->requestCache; // a copy of the cached array, like AVideo's `(object) $wholeObjects`
    }

    public function setDataObject($object)
    {
        $this->database = (array) json_decode((string) json_encode($object), true);
        $this->writes++;
        return true;
    }
}

/** The production store against that plugin: no database, no AVideo, only the option logic. */
final class AvideoBrandingStoreTest extends TestCase
{
    private function store(array $plugins): AvideoBrandingStore
    {
        // The options code never touches the connection, so a Db without a mysqli behind it is enough.
        $db = (new ReflectionClass(Db::class))->newInstanceWithoutConstructor();
        return new AvideoBrandingStore($db, sys_get_temp_dir(), static function (string $name) use ($plugins) {
            return $plugins[$name] ?? false;
        });
    }

    public function testEveryOptionWrittenInOneRunIsStoredNotOnlyTheLastOne(): void
    {
        $gallery = new CachingAvideoPluginDouble(['BigVideo' => true, 'Shorts' => true, 'screenColsLarge' => 6, 'other' => 'keep me']);
        $store = $this->store(['Gallery' => $gallery]);

        $store->setOptionValue('Gallery', 'BigVideo', false);
        $store->setOptionValue('Gallery', 'Shorts', false);
        $store->setOptionValue('Gallery', 'screenColsLarge', 4);

        $this->assertSame(
            ['BigVideo' => false, 'Shorts' => false, 'screenColsLarge' => 4, 'other' => 'keep me'],
            $gallery->database,
            'each write must carry the earlier writes of the same run (AVideo does not refresh its cached copy)'
        );
        $this->assertSame(3, $gallery->writes);
    }

    public function testAnOptionReadsBackAsWrittenInTheSameRun(): void
    {
        $store = $this->store(['Gallery' => new CachingAvideoPluginDouble(['Shorts' => true])]);
        $this->assertTrue($store->optionValue('Gallery', 'Shorts'));
        $store->setOptionValue('Gallery', 'Shorts', false);
        $this->assertFalse($store->optionValue('Gallery', 'Shorts'), 'a check after the write must not read the stale cached value');
    }

    public function testSelectStyleOptionsKeepTheirTypeAndOnlyTheValueChanges(): void
    {
        $plugin = new CachingAvideoPluginDouble(['layout' => (object) ['type' => ['a' => 'A', 'b' => 'B'], 'value' => 'a']]);
        $store = $this->store(['Gallery' => $plugin]);
        $this->assertSame('a', $store->optionValue('Gallery', 'layout'));
        $store->setOptionValue('Gallery', 'layout', 'b');
        $this->assertSame('b', $store->optionValue('Gallery', 'layout'));
        $this->assertSame(['a' => 'A', 'b' => 'B'], $plugin->database['layout']['type']);
        $this->assertSame('b', $plugin->database['layout']['value']);
    }

    public function testUnknownPluginsAndOptionsAreRefusedOrReportedAsMissing(): void
    {
        $store = $this->store(['Gallery' => new CachingAvideoPluginDouble(['Shorts' => true])]);
        $this->assertFalse($store->pluginAvailable('Nope'));
        $this->assertTrue($store->pluginAvailable('Gallery'));
        $this->assertNull($store->optionValue('Nope', 'x'));
        $this->assertNull($store->optionValue('Gallery', 'doesNotExist'));
        $this->expectException(RuntimeException::class);
        $store->setOptionValue('Gallery', 'doesNotExist', 1);
    }

    public function testTheWholePlanFitsTheOptionsAPluginOffers(): void
    {
        // Every option of the plan is written once into a plugin that offers exactly those options: nothing is lost on the way.
        $plugins = [];
        foreach (Branding::options() as $plugin => $options) {
            $stock = [];
            foreach ($options as $option => [$value]) {
                $stock[$option] = is_bool($value) ? !$value : (is_int($value) ? $value + 10 : 'stock');
            }
            $plugins[$plugin] = new CachingAvideoPluginDouble($stock);
        }
        $store = $this->store($plugins);
        foreach (Branding::options() as $plugin => $options) {
            foreach ($options as $option => [$value]) {
                $store->setOptionValue($plugin, $option, $value);
            }
        }
        foreach (Branding::options() as $plugin => $options) {
            foreach ($options as $option => [$value]) {
                $this->assertSame($value, $plugins[$plugin]->database[$option], "$plugin.$option");
            }
        }
    }
}
