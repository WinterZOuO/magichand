<?php

use MagicBusiness\Controllers\Portal\Html;
use PHPUnit\Framework\TestCase;

/**
 * The renderer is the only place that turns portal data into HTML: nothing that came from a user, a video title, a tutor
 * profile or the database may reach the page unescaped, in text, attributes, form values, links or select options.
 */
final class HtmlRendererTest extends TestCase
{
    private const XSS = '<script>alert(1)</script>"\'><img src=x onerror=alert(2)>';

    /** @return array<string,mixed> */
    private function view(array $blocks, array $extra = []): array
    {
        return $extra + [
            'portal' => 'tutor', 'page' => 'dashboard', 'base' => 'https://magichand.test/', 'csrf' => 'tok.en', 'title' => 'Title',
            'nav' => [['page' => 'dashboard', 'label' => 'Dashboard', 'active' => true]], 'portals' => [], 'notice' => null, 'blocks' => $blocks,
        ];
    }

    private function assertSafe(string $html, string $context): void
    {
        $this->assertStringNotContainsString('<script>', $html, $context);
        $this->assertStringNotContainsString('<img src=x', $html, $context);
        $this->assertStringContainsString('&lt;script&gt;', $html, $context);
    }

    public function testTitlesNoticesTextAndNavigationAreEscaped(): void
    {
        $html = Html::page($this->view([['type' => 'text', 'text' => self::XSS]], [
            'title' => self::XSS, 'notice' => ['level' => 'danger', 'text' => self::XSS],
            'nav' => [['page' => 'dashboard', 'label' => self::XSS, 'active' => false]], 'portals' => [['portal' => 'member', 'label' => self::XSS]],
        ]));
        $this->assertSafe($html, 'page chrome');
    }

    public function testTableCellsOfEveryKindAreEscaped(): void
    {
        $rows = [[
            'plain' => self::XSS,
            'link' => ['link' => ['page' => 'order', 'params' => ['order_no' => self::XSS]], 'text' => self::XSS],
            'badge' => ['badge' => self::XSS, 'level' => self::XSS],
            'button' => ['button' => self::XSS, 'action' => 'cancel_order', 'fields' => ['order_no' => self::XSS], 'level' => self::XSS],
            'money' => ['money' => 12345, 'currency' => 'HKD'],
        ]];
        $columns = ['plain' => self::XSS, 'link' => 'L', 'badge' => 'B', 'button' => 'X', 'money' => 'M'];
        $html = Html::page($this->view([['type' => 'table', 'id' => 't', 'title' => self::XSS, 'columns' => $columns, 'rows' => $rows, 'empty' => 'none']]));
        $this->assertSafe($html, 'table');
        $this->assertStringContainsString('HKD 123.45', $html);
        $this->assertStringContainsString('order_no=%3Cscript%3E', $html, 'link parameters are url-encoded');
    }

    public function testKeyValueRowsAndTheEmptyMessageAreEscaped(): void
    {
        $html = Html::page($this->view([
            ['type' => 'kv', 'id' => 'k', 'title' => self::XSS, 'rows' => [[self::XSS, self::XSS], ['Money', ['money' => -500, 'currency' => 'HKD']]]],
            ['type' => 'table', 'id' => 'e', 'title' => '', 'columns' => ['a' => 'A'], 'rows' => [], 'empty' => self::XSS],
        ]));
        $this->assertSafe($html, 'kv and empty table');
        $this->assertStringContainsString('HKD -5.00', $html);
    }

    public function testFormFieldsKeepUserValuesInertInEveryControl(): void
    {
        $fields = [
            ['name' => 'a', 'label' => self::XSS, 'value' => self::XSS, 'type' => 'text', 'help' => self::XSS],
            ['name' => 'b', 'label' => 'B', 'value' => self::XSS, 'type' => 'textarea'],
            ['name' => 'c', 'label' => 'C', 'value' => self::XSS, 'type' => 'select', 'options' => [self::XSS => self::XSS, 'ok' => 'OK']],
            ['name' => 'd', 'label' => 'D', 'value' => true, 'type' => 'checkbox'],
            ['name' => 'e', 'label' => 'E', 'value' => self::XSS, 'type' => 'hidden'],
        ];
        $html = Html::page($this->view([['type' => 'form', 'id' => 'f', 'title' => self::XSS, 'action' => 'save', 'fields' => $fields, 'submit' => self::XSS, 'hidden' => ['videos_id' => self::XSS], 'level' => 'primary']]));
        $this->assertSafe($html, 'form');
        $this->assertStringContainsString('method="post"', $html);
        $this->assertStringContainsString('name="csrf" value="tok.en"', $html, 'every form carries the token');
        $this->assertStringContainsString('name="action" value="save"', $html);
        $this->assertStringContainsString(' checked', $html);
    }

    public function testFilterFormsAreGetFormsWithEscapedValues(): void
    {
        $html = Html::page($this->view([['type' => 'filter', 'id' => 'members-filter', 'page' => 'members', 'fields' => [
            ['name' => 'q', 'label' => self::XSS, 'value' => self::XSS],
            ['name' => 's', 'label' => 'S', 'value' => '', 'type' => 'select', 'options' => ['' => 'Any', 'X' => self::XSS]],
        ]]]));
        $this->assertSafe($html, 'filter');
        $this->assertStringContainsString('method="get"', $html);
        $this->assertStringNotContainsString('name="csrf"', $html, 'a search changes nothing, so it carries no token');
    }

    public function testPagerLinksAreBuiltFromEncodedParameters(): void
    {
        $html = Html::page($this->view([['type' => 'pager', 'page' => 'orders', 'params' => ['q' => self::XSS], 'p' => 2, 'hasNext' => true]]));
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('p=1', $html);
        $this->assertStringContainsString('p=3', $html);
    }

    public function testUrlsAreAssembledFromEncodedPartsOnly(): void
    {
        $this->assertSame('https://magichand.test/plugin/MagicBusiness/view/tutor/index.php', Html::url('https://magichand.test/', 'tutor'));
        $this->assertSame('https://magichand.test/plugin/MagicBusiness/view/tutor/index.php?section=video&videos_id=7', Html::url('https://magichand.test', 'tutor', 'video', ['videos_id' => 7]));
        $url = Html::url('https://magichand.test/', 'member', 'order', ['order_no' => 'a b&c=d#e"<']);
        $this->assertStringContainsString('order_no=a%20b%26c%3Dd%23e%22%3C', $url);
        $this->assertStringNotContainsString('"', $url);
        $this->assertSame('a&amp;b', Html::e('a&b'));
        $this->assertSame('&quot;&#039;', Html::e('"\''));
    }

    public function testPlainJsonCellsDoNotCarryMarkup(): void
    {
        $this->assertSame(['minor' => 1050, 'currency' => 'HKD', 'display' => 'HKD 10.50'], Html::plain(['money' => 1050, 'currency' => 'HKD']));
        $this->assertSame('PAID', Html::plain(['badge' => 'PAID', 'level' => 'success']));
        $this->assertSame('text', Html::plain('text'));
        $this->assertSame(5, Html::plain(5));
    }
}
