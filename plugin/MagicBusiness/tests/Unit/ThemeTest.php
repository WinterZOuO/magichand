<?php

use MagicBusiness\Services\Theme;
use PHPUnit\Framework\TestCase;

/**
 * The brand layer that reaches every AVideo page through the plugin hooks: exactly one stylesheet link in the head,
 * a footer that prints nothing unescaped, and a stylesheet that makes no external request.
 */
final class ThemeTest extends TestCase
{
    private const CSS = 'https://localhost:8443/plugin/MagicBusiness/assets/css/theme.css?cache=1_2';

    private function plugin(array $stored = []): MagicBusiness
    {
        PluginAbstract::$testStoredData = $stored;
        return new MagicBusiness();
    }

    protected function tearDown(): void
    {
        PluginAbstract::$testStoredData = [];
    }

    // ------------------------------------------------------------------ head code ----

    public function testHeadCodeIsExactlyOneStylesheetLink(): void
    {
        $html = Theme::headCode(self::CSS);
        $this->assertSame('<link rel="stylesheet" href="' . self::CSS . '" id="mh-theme">' . "\n", $html);
        // nothing else may be injected into every page: no script, no style, no meta, no second link
        $this->assertSame(1, substr_count($html, '<'));
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<style', $html);
        $this->assertStringNotContainsString('<meta', $html);
    }

    public function testHeadCodeHasNoTypeAttributeSoLayoutDoesNotDeferIt(): void
    {
        // plugin/Layout/Layout.php getTagsLinkCSS() rewrites type="text/css" links into deferred preload links (unstyled flash)
        $this->assertStringNotContainsString('type=', Theme::headCode(self::CSS));
        $layout = MB_AVIDEO_ROOT . '/plugin/Layout/Layout.php';
        if (is_file($layout)) {
            $src = (string) file_get_contents($layout);
            $this->assertStringContainsString("str_replace('type=\"text/css\"'", $src, 'Layout still defers links that carry type="text/css"; our link must keep omitting it');
        }
    }

    public function testHeadCodeEmitsNothingWhenDisabledOrUrlIsUnsafe(): void
    {
        $this->assertSame('', Theme::headCode(self::CSS, false));
        $this->assertSame('', Theme::headCode(''));
        foreach (['javascript:alert(1)', 'data:text/css,body{}', '//evil.example/x.css', '\\\\evil\\x.css', "https://x/\"><script>", 'https://x/a b.css', 'ftp://x/a.css'] as $bad) {
            $this->assertSame('', Theme::headCode($bad), $bad);
        }
    }

    public function testHeadCodeEscapesTheUrl(): void
    {
        $html = Theme::headCode('https://localhost/a.css?x=1&y=2');
        $this->assertStringContainsString('?x=1&amp;y=2', $html);
        $this->assertStringNotContainsString('&y=2', $html);
    }

    public function testPluginHookReturnsTheLinkAndHonoursTheKillSwitch(): void
    {
        $on = $this->plugin()->getHeadCode();
        $this->assertMatchesRegularExpression('#^<link rel="stylesheet" href="[^"]*/plugin/MagicBusiness/assets/css/theme\.css[^"]*" id="mh-theme">\n$#', $on);
        $this->assertSame('', $this->plugin(['themeEnabled' => false])->getHeadCode(), 'themeEnabled=false is the kill switch');
        $this->assertSame('', $this->plugin(['themeEnabled' => false])->getFooterCode());
    }

    // ------------------------------------------------------------------ footer ----

    public function testFooterShowsBrandContactAndTheLicenceCreditWithoutAVersion(): void
    {
        $html = Theme::footerCode('https://localhost:8443/', static fn (string $s): string => $s, 'https://localhost:8443/plugin/MagicBusiness/assets/brand/logo-dark.svg', 2026);
        $this->assertStringContainsString('class="mh-footer"', $html);
        $this->assertStringContainsString('href="https://localhost:8443/contact"', $html);
        $this->assertStringContainsString('&copy; 2026 MagicHand', $html);
        $this->assertStringContainsString('href="https://github.com/WWBN/AVideo" rel="noopener noreferrer"', $html);
        $this->assertStringContainsString('(AGPL-3.0)', $html);
        $this->assertDoesNotMatchRegularExpression('/v?\d+\.\d+\.\d+/', $html, 'the footer must not print a software version');
    }

    public function testFooterEscapesTranslationsAndDropsUnsafeExtraLinks(): void
    {
        $html = Theme::footerCode(
            'https://localhost:8443',
            static fn (string $s): string => '<i>' . $s . '</i>',
            'javascript:alert(1)',
            2026,
            ['Terms' => 'https://example.com/terms?a=1&b=2', 'Evil' => 'javascript:alert(1)', 'Proto' => '//evil.example', '' => 'https://example.com/x', 'Privacy' => '/privacy']
        );
        $this->assertStringNotContainsString('<i>', $html);
        $this->assertStringContainsString('&lt;i&gt;Terms&lt;/i&gt;', $html);
        $this->assertStringContainsString('href="https://example.com/terms?a=1&amp;b=2"', $html);
        $this->assertStringContainsString('href="/privacy"', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('evil.example', $html);
        $this->assertStringNotContainsString('<img', $html, 'an unsafe logo URL falls back to the text wordmark');
        $this->assertStringContainsString('class="mh-footer-wordmark"', $html);
        $this->assertStringContainsString('href="https://localhost:8443/contact"', $html, 'a missing trailing slash is added');
    }

    public function testPluginFooterHookRendersTheFooterFromOptions(): void
    {
        $html = $this->plugin(['footerTermsUrl' => 'https://example.com/terms', 'footerPrivacyUrl' => ''])->getFooterCode();
        $this->assertStringContainsString('class="mh-footer"', $html);
        $this->assertStringContainsString('href="https://example.com/terms"', $html);
        $this->assertStringNotContainsString('Privacy', $html, 'an empty option shows no link');
    }

    // ------------------------------------------------------------------ the stylesheet itself ----

    public function testStylesheetAndFooterLogoExistWhereTheConstantsPoint(): void
    {
        $this->assertFileExists(MB_PLUGIN_DIR . '/' . substr(Theme::STYLESHEET, strlen('plugin/MagicBusiness/')));
        $this->assertFileExists(MB_PLUGIN_DIR . '/' . substr(Theme::FOOTER_LOGO, strlen('plugin/MagicBusiness/')));
    }

    /**
     * The markup (Html.php, Runner.php, Theme.php, NavLinks.php) and theme.css are written separately: a class renamed on one side
     * must not silently lose its look. Classes that are only hooks for tests or scripts are listed here on purpose.
     */
    public function testBrandClassesInTheMarkupAndInTheStylesheetAgree(): void
    {
        $php = '';
        foreach (['Controllers/Portal/Html.php', 'Controllers/Portal/Runner.php', 'Services/Theme.php', 'Services/NavLinks.php'] as $file) {
            $php .= (string) file_get_contents(MB_PLUGIN_DIR . '/' . $file);
        }
        $css = (string) file_get_contents(MB_PLUGIN_DIR . '/assets/css/theme.css');
        preg_match_all('/\bmh-[a-z][a-z0-9-]*[a-z0-9]/', $php, $m);
        $emitted = array_values(array_unique($m[0]));
        preg_match_all('/\.(mh-[a-z][a-z0-9-]*[a-z0-9])/', $css, $c);
        $styled = array_values(array_unique($c[1]));

        // ids and hooks that carry no rule of their own
        $hooksOnly = ['mh-theme', 'mh-nav', 'mh-submit', 'mh-table', 'mh-portal-page', 'mh-portal-member', 'mh-portal-tutor', 'mh-portal-admin'];
        $this->assertNotEmpty($emitted);
        foreach ($emitted as $class) {
            if (!in_array($class, $hooksOnly, true)) {
                $this->assertContains($class, $styled, "the markup emits $class but theme.css has no rule for it (style it, or list it as a hook in this test)");
            }
        }
        foreach ($styled as $class) {
            $this->assertContains($class, $emitted, "theme.css styles .$class but no markup emits it (dead rule: remove it or fix the class name)");
        }
    }

    public function testStylesheetMakesNoExternalRequestAndUsesTheBrandPalette(): void
    {
        $css = (string) file_get_contents(MB_PLUGIN_DIR . '/assets/css/theme.css');
        $this->assertNotSame('', $css);
        $this->assertDoesNotMatchRegularExpression('/@import/i', $css, 'no @import: it adds a request and a render-blocking hop');
        $this->assertDoesNotMatchRegularExpression('#url\(\s*[\'"]?\s*(https?:)?//#i', $css, 'no external URL: no third party sees our visitors');
        $this->assertDoesNotMatchRegularExpression('/expression\s*\(|javascript:|behavior\s*:/i', $css);
        foreach (['--mh-navy', '--mh-purple', '--mh-lavender', '--mh-gold', '--mh-font'] as $token) {
            $this->assertStringContainsString($token . ':', $css, "design token $token is defined");
        }
        $this->assertSame(substr_count($css, '{'), substr_count($css, '}'), 'unbalanced braces');
        $this->assertStringNotContainsString("\r", $css, 'LF line endings');
    }
}
