<?php

namespace MagicBusiness\Services;

/**
 * Production BrandingStore: writes AVideo's own storage the way its admin screens do, and nothing else.
 *   - `configurations` row: plain prepared UPDATE (AVideoConf::save() needs a logged-in admin, a CLI has none; the
 *     repository's set-encoder-url.php uses the same approach);
 *   - plugin options: PluginAbstract::getDataObject() / setDataObject() (stored in plugins.object_data);
 *   - files: below the AVideo root, mode 0664, replaced atomically.
 * Used by install/branding.php (run inside the Streamer container as the web server user).
 */
final class AvideoBrandingStore implements BrandingStore
{
    /** @var Db */
    private $db;
    /** @var string AVideo root with a trailing slash */
    private $root;
    /** @var array<string,object|false> loaded plugin objects */
    private $plugins = [];
    /** @var array<string,object|false> option objects as this process knows them, see options() */
    private $options = [];
    /** @var callable|null plugin name => plugin object (AVideoPlugin::loadPlugin()); a test passes its own */
    private $pluginLoader;

    public function __construct(Db $db, string $systemRootPath, ?callable $pluginLoader = null)
    {
        $this->db = $db;
        $this->root = rtrim($systemRootPath, '/\\') . '/';
        $this->pluginLoader = $pluginLoader;
    }

    public function configValue(string $column): ?string
    {
        $row = $this->db->row('SELECT `' . $this->column($column) . '` AS v FROM configurations WHERE id = 1');
        return $row === null || $row['v'] === null ? null : (string) $row['v'];
    }

    public function setConfigValue(string $column, string $value): void
    {
        $this->db->exec('UPDATE configurations SET `' . $this->column($column) . '` = ?, modified = NOW() WHERE id = 1', [$value]);
    }

    public function pluginAvailable(string $plugin): bool
    {
        return is_object($this->plugin($plugin));
    }

    public function optionValue(string $plugin, string $option)
    {
        $data = $this->options($plugin);
        if (!is_object($data) || !property_exists($data, $option)) {
            return null;
        }
        $value = $data->$option;
        if (is_object($value)) {
            // select / textarea options: {type: ..., value: ...}
            $value = property_exists($value, 'value') ? $value->value : null;
        }
        if ($value === null) {
            return '';
        }
        return is_scalar($value) ? $value : null;
    }

    public function setOptionValue(string $plugin, string $option, $value): void
    {
        $p = $this->plugin($plugin);
        if (!is_object($p)) {
            throw new \RuntimeException('plugin not available: ' . $plugin);
        }
        $data = $this->options($plugin);
        if (!is_object($data) || !property_exists($data, $option)) {
            throw new \RuntimeException('option not available: ' . $plugin . '.' . $option);
        }
        if (is_object($data->$option)) {
            $data->$option->value = $value;
        } else {
            $data->$option = $value;
        }
        if ($p->setDataObject($data) === false) {
            throw new \RuntimeException('could not store ' . $plugin . '.' . $option);
        }
    }

    public function fileHash(string $relativePath): ?string
    {
        $path = $this->path($relativePath);
        return is_file($path) ? (string) sha1_file($path) : null;
    }

    public function putFile(string $relativePath, string $sourceFile): void
    {
        $path = $this->path($relativePath);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('cannot create ' . $dir);
        }
        $tmp = $path . '.tmp' . getmypid();
        if (!@copy($sourceFile, $tmp)) {
            throw new \RuntimeException('cannot write ' . $relativePath);
        }
        @chmod($tmp, 0664);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot replace ' . $relativePath);
        }
    }

    public function regeneratePwaIcons(): void
    {
        if (function_exists('pwaIconsArray') && class_exists('Configuration')) {
            // second argument = delete the old icons first; they are rebuilt from the favicon PNG
            pwaIconsArray(\Configuration::_getFavicon(true), true);
        }
    }

    public function flushCaches(): void
    {
        try {
            if (function_exists('clearCache')) {
                clearCache();
            }
            if (class_exists('ObjectYPT') && method_exists('ObjectYPT', 'deleteALLCache')) {
                \ObjectYPT::deleteALLCache();
            }
        } catch (\Throwable $e) {
            Logger::warning('branding: cache flush failed', ['message' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------------- internals ----

    /** Only the columns Branding manages may be addressed (identifiers cannot be bound as parameters). */
    private function column(string $column): string
    {
        if (!array_key_exists($column, Branding::config()) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            throw new \InvalidArgumentException('column not managed by Branding: ' . $column);
        }
        return $column;
    }

    private function path(string $relativePath): string
    {
        if ($relativePath === '' || strpos($relativePath, '..') !== false || $relativePath[0] === '/' || !preg_match('#^[A-Za-z0-9_./-]+$#', $relativePath)) {
            throw new \InvalidArgumentException('bad path: ' . $relativePath);
        }
        return $this->root . $relativePath;
    }

    /** @return object|false */
    private function plugin(string $name)
    {
        if (!array_key_exists($name, $this->plugins)) {
            if ($this->pluginLoader !== null) {
                $this->plugins[$name] = ($this->pluginLoader)($name);
            } else {
                $this->plugins[$name] = class_exists('AVideoPlugin') ? \AVideoPlugin::loadPlugin($name) : false;
            }
        }
        return $this->plugins[$name];
    }

    /**
     * The option object of a plugin, read from AVideo once and then kept and updated here. AVideo caches it per request
     * (PluginAbstract::$dataObject) and setDataObject() does not refresh that cache: a second getDataObject() in the same process
     * returns the values from before the first write, so every further write would store the old values again (the option written
     * last wins, the others are lost) and a "was it written?" check would read the old value. Writing from our own copy avoids both.
     * @return object|false
     */
    private function options(string $plugin)
    {
        if (!array_key_exists($plugin, $this->options)) {
            $p = $this->plugin($plugin);
            $data = is_object($p) ? $p->getDataObject() : false;
            $this->options[$plugin] = is_object($data) ? $data : false;
        }
        return $this->options[$plugin];
    }
}
