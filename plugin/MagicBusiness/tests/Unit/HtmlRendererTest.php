<?php

use MagicBusiness\Controllers\Portal\Html;
use MagicBusiness\Services\Logger;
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

    protected function tearDown(): void
    {
        Html::setTranslator(null);
        Logger::setSink(null);
        Logger::setThreshold(null);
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

    public function testPortalChromeCarriesTheBrandClassesAndAccessibleNavigation(): void
    {
        $html = Html::page($this->view([], ['portals' => [['portal' => 'member', 'label' => 'Member area']]]));
        $this->assertStringContainsString('class="container-fluid mh-portal mh-portal-tutor" id="mh-portal-tutor"', $html);
        $this->assertStringContainsString('<p class="mh-kicker">Tutor portal</p>', $html);
        $this->assertStringContainsString('<h2 class="mh-title">Title</h2>', $html);
        $this->assertStringContainsString('<nav class="mh-tabs"', $html);
        $this->assertStringContainsString('aria-current="page"', $html, 'the active tab is announced');
        $this->assertStringContainsString('<ul class="nav nav-pills mh-nav-other">', $html);
        $this->assertStringNotContainsString('style=', $html, 'no inline style: the look lives in assets/css/theme.css');
    }

    public function testDashboardFiguresBecomeTilesAndOtherPagesKeepTheTable(): void
    {
        $kv = ['type' => 'kv', 'id' => 'balances', 'title' => 'Your balance', 'rows' => [['Pending', ['money' => 500, 'currency' => 'HKD']], ['Videos', 3]]];
        $dash = Html::page($this->view([$kv], ['page' => 'dashboard']));
        $this->assertStringContainsString('<section class="mh-stats" id="kv-balances">', $dash);
        $this->assertSame(2, substr_count($dash, 'class="mh-stat"'));
        $this->assertStringContainsString('<div class="mh-stat-label">Pending</div>', $dash);
        $this->assertStringContainsString('HKD 5.00', $dash);
        $this->assertStringNotContainsString('<table', $dash);

        $other = Html::page($this->view([$kv], ['page' => 'order']));
        $this->assertStringContainsString('<table class="table table-condensed mh-kv" id="kv-balances">', $other);
        $this->assertStringNotContainsString('class="mh-stat"', $other);
    }

    public function testDashboardTilesEscapeLabelsAndValues(): void
    {
        $html = Html::page($this->view([['type' => 'kv', 'id' => 'k', 'title' => self::XSS, 'rows' => [[self::XSS, self::XSS]]]], ['page' => 'dashboard']));
        $this->assertSafe($html, 'dashboard tiles');
    }

    public function testTheTranslatorSeesFixedTextOnlyAndItsOutputIsStillEscaped(): void
    {
        Html::setTranslator(static function (string $s): string {
            return '<b>' . $s . '</b>';
        });
        $html = Html::page($this->view([
            ['type' => 'table', 'id' => 't', 'title' => 'My table', 'columns' => ['c' => 'Column'], 'rows' => [['c' => 'cell data']], 'empty' => 'none'],
            ['type' => 'pager', 'page' => 'orders', 'params' => [], 'p' => 2, 'hasNext' => true],
        ]));
        $this->assertStringNotContainsString('<b>', $html, 'the translator output is escaped like everything else');
        $this->assertStringContainsString('&lt;b&gt;My table&lt;/b&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;Column&lt;/b&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;Next&lt;/b&gt;', $html);
        $this->assertStringContainsString('>cell data<', $html, 'data cells are never translated');

        Html::setTranslator(null);
        $plain = Html::page($this->view([['type' => 'table', 'id' => 't', 'title' => 'My table', 'columns' => ['c' => 'Column'], 'rows' => [['c' => 'x']], 'empty' => 'none']]));
        $this->assertStringContainsString('<h3 class="mh-card-title">My table</h3>', $plain, 'without a translator the text is shown as written');
    }

    /** Review fix A4: a badge shows a fixed status word, so it is interface text: translated, and the result is escaped. */
    public function testBadgeTextGoesThroughTheTranslatorAndStaysEscaped(): void
    {
        Html::setTranslator(static function (string $s): string {
            return $s === 'PAID' ? 'Paid & "settled"' : '<i>' . $s . '</i>';
        });
        $rows = [['b' => ['badge' => 'PAID', 'level' => 'success']], ['b' => ['badge' => 'PENDING', 'level' => 'warning']]];
        $html = Html::page($this->view([['type' => 'table', 'id' => 't', 'title' => '', 'columns' => ['b' => 'B'], 'rows' => $rows, 'empty' => '']]));
        $this->assertStringContainsString('<span class="label label-success mh-badge">Paid &amp; &quot;settled&quot;</span>', $html);
        $this->assertStringContainsString('<span class="label label-warning mh-badge">&lt;i&gt;PENDING&lt;/i&gt;</span>', $html);
        $this->assertStringNotContainsString('<i>', $html, 'translator output inside a badge is escaped like everything else');
        $this->assertSame('PAID', Html::plain(['badge' => 'PAID', 'level' => 'success']), 'the JSON form is for machines and is never translated');

        Html::setTranslator(null);
        $plain = Html::page($this->view([['type' => 'table', 'id' => 't', 'title' => '', 'columns' => ['b' => 'B'], 'rows' => [['b' => ['badge' => 'PAID', 'level' => 'success']]], 'empty' => '']]));
        $this->assertStringContainsString('<span class="label label-success mh-badge">PAID</span>', $plain, 'without a translator the word is shown as written');
    }

    /** Review fix A5: an unknown block type renders nothing in the page but is no longer silent. */
    public function testAnUnknownBlockTypeRendersNothingAndIsLogged(): void
    {
        $lines = [];
        Logger::setThreshold('warning');
        Logger::setSink(static function (string $level, string $line) use (&$lines): void {
            $lines[] = [$level, $line];
        });
        $html = Html::page($this->view([
            ['type' => 'text', 'text' => 'before'],
            ['type' => 'carousel', 'id' => 'x1', 'note' => 'cell-data-that-must-not-be-logged'],
            ['type' => 'text', 'text' => 'after'],
        ], ['page' => 'orders', 'portal' => 'member']));
        $this->assertStringContainsString('before', $html);
        $this->assertStringContainsString('after', $html);
        $this->assertStringNotContainsString('carousel', $html, 'nothing of an unknown block reaches the page');
        $this->assertStringNotContainsString('cell-data-that-must-not-be-logged', $html);
        $this->assertCount(1, $lines, 'one warning per unknown block');
        $this->assertSame('warning', $lines[0][0]);
        $this->assertStringContainsString('unknown block type', $lines[0][1]);
        $this->assertStringContainsString('"type":"carousel"', $lines[0][1]);
        $this->assertStringContainsString('"page":"orders"', $lines[0][1]);
        $this->assertStringContainsString('"portal":"member"', $lines[0][1]);
        $this->assertStringNotContainsString('cell-data-that-must-not-be-logged', $lines[0][1], 'block contents are never logged');
    }

    public function testMalformedBlocksAreLoggedWithoutPhpNoticesAndKnownBlocksStayQuiet(): void
    {
        $lines = [];
        Logger::setThreshold('warning');
        Logger::setSink(static function (string $level, string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $html = Html::page($this->view([[], ['type' => ['nested']], ['type' => str_repeat('x', 500)], ['type' => 'text', 'text' => 'ok']]));
        $this->assertStringContainsString('ok', $html);
        $this->assertCount(3, $lines, 'the three malformed blocks are reported, the text block is not');
        $this->assertStringContainsString('"type":"NULL"', $lines[0], 'a missing type is described by its type name');
        $this->assertStringContainsString('"type":"array"', $lines[1]);
        $this->assertLessThan(400, strlen($lines[2]), 'a very long type is cut');
    }

    public function testBadgesAndRowButtonsKeepTheirSecurityMarkup(): void
    {
        $rows = [['b' => ['badge' => 'PAID', 'level' => 'success'], 'x' => ['button' => 'Cancel', 'action' => 'cancel_order', 'fields' => ['order_no' => 'A1'], 'level' => 'danger']]];
        $html = Html::page($this->view([['type' => 'table', 'id' => 't', 'title' => '', 'columns' => ['b' => 'B', 'x' => 'X'], 'rows' => $rows, 'empty' => '']]));
        $this->assertStringContainsString('<span class="label label-success mh-badge">PAID</span>', $html);
        $this->assertStringContainsString('<form method="post" class="mh-inline-form"', $html);
        $this->assertStringContainsString('name="csrf" value="tok.en"', $html, 'a button in a table is a POST form with the token');
        $this->assertStringContainsString('name="action" value="cancel_order"', $html);
        $this->assertStringContainsString('class="btn btn-xs btn-danger"', $html);
    }

    public function testEveryFormThatChangesStateIsAPostFormWithTheTokenAndFiltersAreGet(): void
    {
        $html = Html::page($this->view([
            ['type' => 'form', 'id' => 'f', 'title' => 'T', 'action' => 'save', 'fields' => [['name' => 'a', 'label' => 'A', 'value' => '']], 'submit' => 'Save', 'level' => 'primary'],
            ['type' => 'filter', 'id' => 'q', 'page' => 'orders', 'fields' => [['name' => 'q', 'label' => 'Search', 'value' => '']]],
        ]));
        preg_match_all('/<form[^>]*>/', $html, $m);
        $this->assertCount(2, $m[0]);
        $this->assertStringContainsString('method="post"', $m[0][0]);
        $this->assertStringContainsString('method="get"', $m[0][1]);
        $this->assertSame(1, substr_count($html, 'name="csrf"'), 'only the state-changing form carries a token');
        $this->assertStringContainsString('class="btn btn-primary mh-submit"', $html);
        $this->assertStringNotContainsString('style=', $html);
    }
}
