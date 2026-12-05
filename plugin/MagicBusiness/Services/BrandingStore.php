<?php

namespace MagicBusiness\Services;

/**
 * Everything Branding needs from AVideo, behind one small interface so the idempotency of the apply step is unit-tested
 * with an in-memory fake. The production implementation is AvideoBrandingStore (AVideo's own storage: the
 * `configurations` row, plugin options in `plugins.object_data`, files under videos/).
 */
interface BrandingStore
{
    /** Value of a column of the single `configurations` row, or null when the row/column is missing. */
    public function configValue(string $column): ?string;

    public function setConfigValue(string $column, string $value): void;

    /** Is the plugin installed (class loadable)? Enabled state is irrelevant: options are stored either way. */
    public function pluginAvailable(string $plugin): bool;

    /**
     * Current value of one plugin option: a scalar (select options give their selected value), or null when the option
     * does not exist in this AVideo version.
     *
     * @return bool|int|float|string|null
     */
    public function optionValue(string $plugin, string $option);

    /** @param bool|int|float|string $value */
    public function setOptionValue(string $plugin, string $option, $value): void;

    /** sha1 of a file below the AVideo root (e.g. "videos/favicon.png"), null when it does not exist. */
    public function fileHash(string $relativePath): ?string;

    /** Copy a file from the plugin's brand directory to a path below the AVideo root (creates directories). */
    public function putFile(string $relativePath, string $sourceFile): void;

    /** Regenerate the PWA icons (videos/faviconPWA*.png) from the current favicon. */
    public function regeneratePwaIcons(): void;

    /** Drop AVideo's caches so the change is visible at once. */
    public function flushCaches(): void;
}
