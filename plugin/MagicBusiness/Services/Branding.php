<?php

namespace MagicBusiness\Services;

/**
 * The MagicHand look that lives in AVideo's OWN settings (docs/frontend/THEME.md): site title, logo, favicon, and a few
 * plugin options (Gallery home page, CustomizeAdvanced menus, MobileManager PWA colours). The stylesheet and the footer
 * need no setting: they come from this plugin's hooks.
 *
 * run() makes the store match the plan and is IDEMPOTENT: a second run reports no change. Two kinds of setting:
 *   enforce : the look depends on it, so the plan value is always restored;
 *   seed    : owner-editable content (description, keywords): written only while the field is empty or still holds
 *             AVideo's stock default, so a later edit in the admin screens is never overwritten.
 *
 * Nothing here touches an AVideo core file; the store writes the same rows and files the admin screens write.
 * Entry points: install/branding.php (CLI) and deployment/scripts/apply-branding.sh.
 */
final class Branding
{
    public const STATUS_CHANGED = 'changed';
    public const STATUS_UNCHANGED = 'unchanged';
    public const STATUS_WOULD_CHANGE = 'would change';
    public const STATUS_KEPT = 'kept (owner value)';
    public const STATUS_SKIPPED = 'skipped';

    /**
     * Files copied from plugin/MagicBusiness/assets/brand/ into the AVideo tree (what the admin "logo" and "favicon"
     * upload writes). [target below the AVideo root, source file name in assets/brand, purpose]
     *
     * @return list<array{0:string,1:string,2:string}>
     */
    public static function files(): array
    {
        return [
            ['videos/userPhoto/logo.png', 'logo.png', 'logo: navbar, e-mails (on white), error pages, Open Graph'],
            ['videos/favicon.png', 'favicon.png', 'favicon / app icon (PNG); PWA icons are generated from it'],
            ['videos/favicon.ico', 'favicon.ico', 'favicon (ICO)'],
        ];
    }

    /**
     * Columns of the `configurations` row. [column => [value, mode, stock values treated as unset, purpose]]
     *
     * @return array<string,array{0:string,1:string,2:list<string>,3:string}>
     */
    public static function config(): array
    {
        return [
            'webSiteTitle' => ['MagicHand', 'enforce', [], 'site title (page titles, logo alt, PWA name, e-mails)'],
            'logo' => ['videos/userPhoto/logo.png', 'enforce', [], 'logo path read by AVideo (file is installed above)'],
            'description' => ['Magic tutorials from professional magicians.', 'seed', [''], 'site description (admin screens and API)'],
        ];
    }

    /**
     * Plugin options. [plugin => [option => [value, mode, stock values treated as unset, purpose]]]
     *
     * @return array<string,array<string,array{0:mixed,1:string,2:list<mixed>,3:string}>>
     */
    public static function options(): array
    {
        return [
            'CustomizeAdvanced' => [
                'keywords' => ['magic, magic tutorials, magic tricks, card magic, coin magic, learn magic', 'seed', ['AVideo, videos, live, movies'], 'meta keywords'],
                'twitter_site' => ['', 'seed', ['@localhost'], 'twitter:site meta tag (stock value "@localhost" is wrong for any site)'],
                'disableAboutLeftMenu' => [true, 'enforce', [], 'hide the stock About entry (a religious quote and server information)'],
                'disableHelpLeftMenu' => [true, 'enforce', [], 'hide the stock Help entry (AVideo documentation)'],
            ],
            'Gallery' => [
                // The home page is AVideo's Gallery plugin; these options turn it into a tutorial catalogue.
                'allowSwitchTheme' => [false, 'enforce', [], 'no visitor theme picker (19 themes would replace the MagicHand look)'],
                'BigVideo' => [false, 'enforce', [], 'no "big video" card above the catalogue (true brings the stock one back)'],
                // Select option (stored as {type, value}); 0 = Disable, 1 = Show Live and VOD (stock), 2 = Show Live Only.
                // 2 would bring the player back only while a live class runs, but it asks the Live plugin's stats service on every home page
                // view, and without a streaming server that is a 4-second timeout: 0 until MagicHand runs live classes.
                'BigVideoLive' => [0, 'enforce', [], 'no autoplaying player above the catalogue: the tutorial rows start at the top of the page (stock 1 shows the latest live stream or video)'],
                'screenColsLarge' => [4, 'enforce', [], 'four tutorials per row on large screens (stock 6 makes thumbnails too small)'],
                'Shorts' => [false, 'enforce', [], 'no Shorts row'],
                'PrivateContent' => [false, 'enforce', [], 'no AVideo user-group content row (access is decided by MagicBusiness)'],
                'MostWatched' => [false, 'enforce', [], 'one popularity row is enough (MostPopular stays)'],
                'SortByName' => [false, 'enforce', [], 'no alphabetical row'],
                'SuggestedOrder' => [1, 'enforce', [], 'row order: featured first'],
                'DateAddedOrder' => [2, 'enforce', [], 'row order: newest tutorials'],
                'TrendingOrder' => [3, 'enforce', [], 'row order: trending'],
                'MostPopularOrder' => [4, 'enforce', [], 'row order: most popular'],
                'PlayListsOrder' => [5, 'enforce', [], 'row order: playlists'],
                'CategoriesOrder' => [6, 'enforce', [], 'row order: categories'],
                'SubscribedChannelsOrder' => [7, 'enforce', [], 'row order: channels the visitor follows'],
                'SubscribedTagsOrder' => [8, 'enforce', [], 'row order: followed tags'],
            ],
            'MobileManager' => [
                'pwa_background_color' => ['#1E1440', 'enforce', [], 'web app manifest colours: MagicHand navy'],
                'playStoreApp' => ['', 'enforce', [], 'stock value advertises AVideo\'s own Android app in the manifest'],
                'appleStoreApp' => ['', 'enforce', [], 'stock value advertises AVideo\'s own iOS app in the manifest'],
            ],
        ];
    }

    /**
     * Make the store match the plan.
     *
     * @param string $brandDir absolute path of plugin/MagicBusiness/assets/brand
     * @param bool   $apply    false = report only (nothing is written)
     * @return list<array{group:string,name:string,status:string,detail:string}>
     */
    public static function run(BrandingStore $store, string $brandDir, bool $apply = true): array
    {
        $report = [];
        $faviconChanged = false;
        $anyChange = false;
        $change = static function (bool $apply): string {
            return $apply ? self::STATUS_CHANGED : self::STATUS_WOULD_CHANGE;
        };

        // 1. files
        foreach (self::files() as [$target, $source, $purpose]) {
            $src = rtrim($brandDir, '/\\') . '/' . $source;
            if (!is_file($src)) {
                $report[] = self::row('file', $target, self::STATUS_SKIPPED, 'source missing: assets/brand/' . $source);
                continue;
            }
            if ($store->fileHash($target) === sha1_file($src)) {
                $report[] = self::row('file', $target, self::STATUS_UNCHANGED, $purpose);
                continue;
            }
            if ($apply) {
                $store->putFile($target, $src);
            }
            $anyChange = true;
            $faviconChanged = $faviconChanged || strpos($target, 'favicon') !== false;
            $report[] = self::row('file', $target, $change($apply), $purpose);
        }

        // 2. configurations row
        foreach (self::config() as $column => [$value, $mode, $stock, $purpose]) {
            $current = $store->configValue($column);
            $row = self::decide('config', $column, $current, $value, $mode, $stock, $purpose);
            if ($row['status'] === self::STATUS_CHANGED) {
                if ($apply) {
                    $store->setConfigValue($column, (string) $value);
                } else {
                    $row['status'] = self::STATUS_WOULD_CHANGE;
                }
                $anyChange = true;
            }
            $report[] = $row;
        }

        // 3. plugin options
        foreach (self::options() as $plugin => $options) {
            foreach ($options as $option => [$value, $mode, $stock, $purpose]) {
                $name = $plugin . '.' . $option;
                if (!$store->pluginAvailable($plugin)) {
                    $report[] = self::row('option', $name, self::STATUS_SKIPPED, 'plugin ' . $plugin . ' is not installed');
                    continue;
                }
                $current = $store->optionValue($plugin, $option);
                if ($current === null) {
                    $report[] = self::row('option', $name, self::STATUS_SKIPPED, 'option does not exist in this AVideo version');
                    continue;
                }
                $row = self::decide('option', $name, $current, $value, $mode, $stock, $purpose);
                if ($row['status'] === self::STATUS_CHANGED) {
                    if ($apply) {
                        $store->setOptionValue($plugin, $option, $value);
                    } else {
                        $row['status'] = self::STATUS_WOULD_CHANGE;
                    }
                    $anyChange = true;
                }
                $report[] = $row;
            }
        }

        // 4. derived data and caches (only when something changed)
        if ($apply && $faviconChanged) {
            $store->regeneratePwaIcons();
            $report[] = self::row('derived', 'videos/faviconPWA*.png', self::STATUS_CHANGED, 'PWA icons regenerated from the favicon');
        }
        if ($apply && $anyChange) {
            $store->flushCaches();
            $report[] = self::row('derived', 'caches', self::STATUS_CHANGED, 'AVideo caches flushed');
        }
        return $report;
    }

    /** Number of rows that changed (or would change). */
    public static function changes(array $report): int
    {
        $n = 0;
        foreach ($report as $row) {
            if ($row['group'] !== 'derived' && ($row['status'] === self::STATUS_CHANGED || $row['status'] === self::STATUS_WOULD_CHANGE)) {
                $n++;
            }
        }
        return $n;
    }

    /** Number of rows skipped because the AVideo version lacks the plugin, option or source file. */
    public static function skipped(array $report): int
    {
        $n = 0;
        foreach ($report as $row) {
            if ($row['status'] === self::STATUS_SKIPPED) {
                $n++;
            }
        }
        return $n;
    }

    // ------------------------------------------------------------------- internals ----

    /**
     * @param mixed       $current
     * @param mixed       $desired
     * @param list<mixed> $stock
     * @return array{group:string,name:string,status:string,detail:string}
     */
    private static function decide(string $group, string $name, $current, $desired, string $mode, array $stock, string $purpose): array
    {
        if (self::canon($current) === self::canon($desired)) {
            return self::row($group, $name, self::STATUS_UNCHANGED, $purpose);
        }
        if ($mode === 'seed') {
            $isStock = self::canon($current) === '';
            foreach ($stock as $s) {
                $isStock = $isStock || self::canon($current) === self::canon($s);
            }
            if (!$isStock) {
                return self::row($group, $name, self::STATUS_KEPT, $purpose);
            }
        }
        return self::row($group, $name, self::STATUS_CHANGED, $purpose);
    }

    /** Compare values the way AVideo stores them: booleans as 1/0, everything else as trimmed text. */
    private static function canon($value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($value === null) {
            return '';
        }
        $text = trim((string) $value);
        return strtolower($text) === 'true' ? '1' : (strtolower($text) === 'false' ? '0' : $text);
    }

    /** @return array{group:string,name:string,status:string,detail:string} */
    private static function row(string $group, string $name, string $status, string $detail): array
    {
        return ['group' => $group, 'name' => $name, 'status' => $status, 'detail' => $detail];
    }
}
