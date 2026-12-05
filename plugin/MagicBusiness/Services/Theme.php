<?php

namespace MagicBusiness\Services;

use MagicBusiness\Controllers\Portal\Html;

/**
 * The MagicHand brand layer, delivered through AVideo's own plugin hooks only (docs/frontend/THEME.md):
 *
 *   headCode()   : the ONE stylesheet link added to every page <head> (hook getHeadCode()).
 *   footerCode() : the MagicHand footer (hook getFooterCode()). The stock footer, which prints the exact AVideo version
 *                  to every visitor, is hidden by theme.css and replaced by this one.
 *
 * Pure functions of their arguments: the plugin class passes AVideo's getURL() result and __() so that the unit tests
 * need neither. Everything that reaches the page is escaped with Html::e().
 */
final class Theme
{
    /** Path of the stylesheet relative to the AVideo root (the plugin directory is plugin/MagicBusiness). */
    public const STYLESHEET = 'plugin/MagicBusiness/assets/css/theme.css';
    /** id of the <link>; tests and the acceptance script look for it. */
    public const LINK_ID = 'mh-theme';
    /** Dark-background logo shown in the footer (path relative to the AVideo root); a PNG so that the lettering is the brand's own on every machine. */
    public const FOOTER_LOGO = 'plugin/MagicBusiness/assets/brand/logo-dark.png';

    /**
     * The only thing this plugin adds to <head>: a stylesheet link.
     *
     * No type="text/css" on purpose: AVideo's Layout plugin turns every link that carries it (and is not on its
     * critical list) into a deferred "preload ... onload" link, which shows an unstyled page first
     * (plugin/Layout/Layout.php getTagsLinkCSS). A link without the attribute is left where it is.
     *
     * @param string $stylesheetUrl absolute URL or root-relative path (AVideo's getURL() result)
     */
    public static function headCode(string $stylesheetUrl, bool $enabled = true): string
    {
        if (!$enabled || !self::isSafeUrl($stylesheetUrl)) {
            return '';
        }
        return '<link rel="stylesheet" href="' . Html::e($stylesheetUrl) . '" id="' . self::LINK_ID . '">' . "\n";
    }

    /**
     * The MagicHand footer block.
     *
     * @param string                  $siteRootUrl    AVideo's webSiteRootURL (ends with a slash)
     * @param callable(string):string $translate      AVideo's __() in production (the result is escaped here), identity in tests
     * @param string                  $logoUrl        URL of the dark-background logo (getURL() result), '' = text only
     * @param int                     $year           current year (injected so tests are stable)
     * @param array<string,string>    $extraLinks     label => URL, rendered only when the URL is http(s) or root-relative
     */
    public static function footerCode(string $siteRootUrl, callable $translate, string $logoUrl, int $year, array $extraLinks = []): string
    {
        $root = rtrim($siteRootUrl, '/') . '/';
        $brand = Html::e('MagicHand');
        $mark = self::isSafeUrl($logoUrl)
            ? '<img src="' . Html::e($logoUrl) . '" alt="' . $brand . '" height="36">'
            : '<span class="mh-footer-wordmark">' . $brand . '</span>';

        $links = [];
        $links[] = '<a href="' . Html::e($root . 'contact') . '">' . Html::e($translate('Contact')) . '</a>';
        foreach ($extraLinks as $label => $url) {
            $label = trim((string) $label);
            $url = trim((string) $url);
            if ($label !== '' && self::isSafeUrl($url)) {
                $links[] = '<a href="' . Html::e($url) . '">' . Html::e($translate($label)) . '</a>';
            }
        }

        return '<div class="mh-footer" id="mh-footer" role="contentinfo">'
            . '<div class="mh-footer-inner">'
            . '<a class="mh-footer-brand" href="' . Html::e($root) . '">' . $mark . '</a>'
            . '<p class="mh-footer-tagline">' . Html::e($translate('Learn magic from professional magicians.')) . '</p>'
            . '<ul class="mh-footer-links"><li>' . implode('</li><li>', $links) . '</li></ul>'
            . '<p class="mh-footer-legal">&copy; ' . (int) $year . ' ' . $brand . ' &middot; '
            . Html::e($translate('Powered by')) . ' <a href="https://github.com/WWBN/AVideo" rel="noopener noreferrer" target="_blank">AVideo</a> (AGPL-3.0)</p>'
            . '</div></div>';
    }

    /**
     * Only http(s) URLs and root-relative paths ("/x", not "//host") may reach an href/src attribute.
     */
    public static function isSafeUrl(string $url): bool
    {
        $url = trim($url);
        // a valid URL has no control character, space, quote, angle bracket, backtick or backslash
        if ($url === '' || preg_match('/[\x00-\x20\x7F"\'<>`\\\\]/', $url)) {
            return false;
        }
        if (preg_match('#^https?://[^/\s]+#i', $url)) {
            return true;
        }
        return $url[0] === '/' && !(isset($url[1]) && ($url[1] === '/' || $url[1] === '\\'));
    }
}
