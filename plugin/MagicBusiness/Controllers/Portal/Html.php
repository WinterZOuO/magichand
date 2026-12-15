<?php

namespace MagicBusiness\Controllers\Portal;

use MagicBusiness\Services\Logger;
use MagicBusiness\Services\Money;

/**
 * The only place that turns a portal view model into HTML. Every value that reaches the page goes through e()
 * (htmlspecialchars, quotes included); URLs are assembled here from page names (safe identifiers) and url-encoded
 * parameters, never from free text. Cells are plain scalars or one of: money, link, badge, button (see Portal helpers).
 * A block of a type this renderer does not know renders nothing and is logged (Logger, warning), see block().
 */
final class Html
{
    /** Names of the portals, shown above the page title (translated, like every fixed interface string). */
    private const PORTAL_LABELS = ['member' => 'Member area', 'tutor' => 'Tutor portal', 'admin' => 'Admin portal'];

    /** @var (callable(string):string)|null translator for FIXED interface text; null = English as written */
    private static $translator = null;

    public static function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Install the translator for the fixed interface text (titles, tab and column labels, buttons, help).
     * Runner passes AVideo's __($s, true) so a locale file can translate the portals; unit tests leave it unset.
     * Values that come from data (names, amounts, plain cells, select options) never go through it. Badge text is the
     * exception on purpose: a badge shows a fixed status word (PAID, FAILED, OK ...) that is interface text, so it is
     * translated like a button label. Whatever the translator returns is escaped like any other string. The JSON
     * representation of a page (plain()) is never translated: it is for machines.
     *
     * @param (callable(string):string)|null $translator
     */
    public static function setTranslator(?callable $translator): void
    {
        self::$translator = $translator;
    }

    /** A fixed interface string, translated when a translator is installed. @param mixed $text */
    private static function t($text): string
    {
        $text = (string) $text;
        return $text !== '' && self::$translator !== null ? (string) (self::$translator)($text) : $text;
    }

    /** Address of a portal page. @param array<string,scalar> $params */
    public static function url(string $base, string $portal, ?string $page = null, array $params = []): string
    {
        $query = $page === null ? [] : [Request::PAGE_PARAM => $page];
        return rtrim($base, '/') . '/plugin/MagicBusiness/view/' . rawurlencode($portal) . '/index.php' . ($query + $params ? '?' . http_build_query($query + $params, '', '&', PHP_QUERY_RFC3986) : '');
    }

    /**
     * Inner HTML of a page (the front controller puts it inside AVideo's layout). The look comes from
     * assets/css/theme.css (classes mh-*); Bootstrap 3 classes stay on every element so the page is still
     * usable when the stylesheet is switched off.
     * @param array<string,mixed> $v view model
     */
    public static function page(array $v): string
    {
        $base = (string) ($v['base'] ?? '');
        $portal = (string) ($v['portal'] ?? '');
        $kicker = self::PORTAL_LABELS[$portal] ?? '';
        $out = '<div class="container-fluid mh-portal mh-portal-' . self::e($portal) . '" id="mh-portal-' . self::e($portal) . '">';
        $out .= '<header class="mh-portal-head"><div>'
            . ($kicker !== '' ? '<p class="mh-kicker">' . self::e(self::t($kicker)) . '</p>' : '')
            . '<h2 class="mh-title">' . self::e(self::t($v['title'] ?? '')) . '</h2></div></header>';
        $out .= '<nav class="mh-tabs" aria-label="' . self::e(self::t('Sections')) . '"><ul class="nav nav-pills mh-nav">';
        foreach ($v['nav'] ?? [] as $n) {
            $out .= '<li' . (!empty($n['active']) ? ' class="active"' : '') . '><a href="' . self::e(self::url($base, $portal, $n['page'])) . '"'
                . (!empty($n['active']) ? ' aria-current="page"' : '') . '>' . self::e(self::t($n['label'])) . '</a></li>';
        }
        $out .= '</ul>';
        if (!empty($v['portals'])) {
            $out .= '<ul class="nav nav-pills mh-nav-other">';
            foreach ($v['portals'] as $p) {
                $out .= '<li><a href="' . self::e(self::url($base, $p['portal'])) . '">' . self::e(self::t($p['label'])) . '</a></li>';
            }
            $out .= '</ul>';
        }
        $out .= '</nav>';
        if (!empty($v['notice'])) {
            $out .= self::notice((string) $v['notice']['level'], (string) $v['notice']['text']);
        }
        foreach ($v['blocks'] ?? [] as $b) {
            $out .= self::block($b, $v);
        }
        return $out . '</div>';
    }

    /** @param array<string,mixed> $b @param array<string,mixed> $v */
    private static function block(array $b, array $v): string
    {
        $id = self::e($b['id'] ?? '');
        $titleText = isset($b['title']) && $b['title'] !== '' ? self::e(self::t($b['title'])) : '';
        $title = $titleText !== '' ? '<h3 class="mh-card-title">' . $titleText . '</h3>' : '';
        switch ($b['type'] ?? '') {
            case 'notice':
                return self::notice((string) $b['level'], (string) $b['text']);
            case 'text':
                return '<p class="mh-text">' . self::e(self::t($b['text'])) . '</p>';
            case 'kv':
                if (($v['page'] ?? '') === 'dashboard') {
                    // dashboard figures as tiles; every other page keeps the key/value table
                    $tiles = '';
                    foreach ($b['rows'] as $r) {
                        $tiles .= '<div class="mh-stat"><div class="mh-stat-label">' . self::e(self::t($r[0])) . '</div><div class="mh-stat-value">' . self::cell($r[1], $v) . '</div></div>';
                    }
                    return '<section class="mh-stats" id="kv-' . $id . '">' . ($titleText !== '' ? '<h3 class="mh-stats-title">' . $titleText . '</h3>' : '') . $tiles . '</section>';
                }
                $rows = '';
                foreach ($b['rows'] as $r) {
                    $rows .= '<tr><th>' . self::e(self::t($r[0])) . '</th><td>' . self::cell($r[1], $v) . '</td></tr>';
                }
                return '<section class="mh-card">' . $title . '<table class="table table-condensed mh-kv" id="kv-' . $id . '"><tbody>' . $rows . '</tbody></table></section>';
            case 'table':
                return '<section class="mh-card">' . $title . self::table($b, $v) . '</section>';
            case 'form':
                return '<section class="mh-card">' . $title . self::form($b, $v) . '</section>';
            case 'filter':
                return self::filter($b, $v);
            case 'pager':
                $p = (int) $b['p'];
                $link = static function (int $to, string $label) use ($b, $v): string {
                    return '<a class="btn btn-default btn-xs" href="' . self::e(self::url((string) $v['base'], (string) $v['portal'], (string) $b['page'], ['p' => $to] + $b['params'])) . '">' . self::e(self::t($label)) . '</a>';
                };
                return '<nav class="mh-pager" aria-label="' . self::e(self::t('Pages')) . '">' . ($p > 1 ? $link($p - 1, 'Previous') : '')
                    . '<span>' . self::e(self::t('Page')) . ' ' . $p . '</span>' . (!empty($b['hasNext']) ? $link($p + 1, 'Next') : '') . '</nav>';
        }
        // A block type this renderer does not know is a bug in a view model (a typo, a block added to a portal but not here).
        // Nothing of it is rendered, in production least of all (no half page, no raw data), but it must not vanish silently
        // either: one warning per occurrence names the portal, the page and the type. Cell values are never logged.
        Logger::warning('portal renderer: unknown block type, nothing rendered', [
            'type' => self::loggable($b['type'] ?? null),
            'page' => self::loggable($v['page'] ?? null),
            'portal' => self::loggable($v['portal'] ?? null),
        ]);
        return '';
    }

    /** A short, safe description of a value for a log line: scalars (cut to 60 characters) as text, anything else as its type name. @param mixed $value */
    private static function loggable($value): string
    {
        return is_scalar($value) ? substr((string) $value, 0, 60) : gettype($value);
    }

    /** @param array<string,mixed> $b @param array<string,mixed> $v */
    private static function table(array $b, array $v): string
    {
        $id = self::e($b['id'] ?? '');
        if (!$b['rows']) {
            return '<p class="text-muted mh-empty" id="tbl-' . $id . '">' . self::e(self::t($b['empty'] ?? 'Nothing to show.')) . '</p>';
        }
        $out = '<div class="table-responsive"><table class="table table-condensed table-striped mh-table" id="tbl-' . $id . '"><thead><tr>';
        foreach ($b['columns'] as $label) {
            $out .= '<th scope="col">' . self::e(self::t($label)) . '</th>';
        }
        $out .= '</tr></thead><tbody>';
        foreach ($b['rows'] as $row) {
            $out .= '<tr>';
            foreach (array_keys($b['columns']) as $key) {
                $out .= '<td>' . self::cell($row[$key] ?? '', $v) . '</td>';
            }
            $out .= '</tr>';
        }
        return $out . '</tbody></table></div>';
    }

    /** @param array<string,mixed> $b @param array<string,mixed> $v */
    private static function form(array $b, array $v): string
    {
        $out = '<form method="post" class="form-horizontal mh-form" id="form-' . self::e($b['id'] ?? '') . '" action="' . self::e(self::url((string) $v['base'], (string) $v['portal'])) . '">';
        $out .= self::hidden($v, (string) $b['action'], $b['hidden'] ?? []);
        foreach ($b['fields'] as $f) {
            $out .= self::field($f);
        }
        return $out . '<div class="form-group"><div class="col-sm-offset-3 col-sm-9"><button type="submit" class="btn btn-' . self::e($b['level'] ?? 'primary') . ' mh-submit">' . self::e(self::t($b['submit'])) . '</button></div></div></form>';
    }

    /** A GET search form above a list. @param array<string,mixed> $b @param array<string,mixed> $v */
    private static function filter(array $b, array $v): string
    {
        $out = '<form method="get" class="form-inline mh-filter" id="filter-' . self::e($b['id'] ?? '') . '" action="' . self::e(self::url((string) $v['base'], (string) $v['portal'])) . '">'
            . '<input type="hidden" name="' . Request::PAGE_PARAM . '" value="' . self::e($b['page']) . '">';
        foreach ($b['fields'] as $f) {
            $name = self::e($f['name']);
            $out .= '<div class="mh-filter-field"><label for="q-' . $name . '">' . self::e(self::t($f['label'])) . '</label>';
            if (($f['type'] ?? 'text') === 'select') {
                $out .= '<select class="form-control" id="q-' . $name . '" name="' . $name . '">';
                foreach ($f['options'] as $ov => $ol) {
                    $out .= '<option value="' . self::e($ov) . '"' . ((string) $ov === (string) ($f['value'] ?? '') ? ' selected' : '') . '>' . self::e($ol) . '</option>';
                }
                $out .= '</select>';
            } else {
                $out .= '<input class="form-control" type="text" id="q-' . $name . '" name="' . $name . '" value="' . self::e($f['value'] ?? '') . '">';
            }
            $out .= '</div>';
        }
        return $out . '<button type="submit" class="btn btn-default">' . self::e(self::t('Filter')) . '</button></form>';
    }

    /** @param array<string,mixed> $f */
    private static function field(array $f): string
    {
        $name = self::e($f['name']);
        $type = (string) ($f['type'] ?? 'text');
        $val = $f['value'] ?? '';
        $req = !empty($f['required']) ? ' required' : '';
        if ($type === 'hidden') {
            return '<input type="hidden" name="' . $name . '" value="' . self::e($val) . '">';
        }
        $out = '<div class="form-group"><label class="col-sm-3 control-label" for="f-' . $name . '">' . self::e(self::t($f['label'] ?? $f['name'])) . '</label><div class="col-sm-9">';
        if ($type === 'textarea') {
            $out .= '<textarea class="form-control" rows="4" id="f-' . $name . '" name="' . $name . '"' . $req . '>' . self::e($val) . '</textarea>';
        } elseif ($type === 'select') {
            $out .= '<select class="form-control" id="f-' . $name . '" name="' . $name . '"' . $req . '>';
            foreach ($f['options'] as $ov => $ol) {
                $out .= '<option value="' . self::e($ov) . '"' . ((string) $ov === (string) $val ? ' selected' : '') . '>' . self::e($ol) . '</option>';
            }
            $out .= '</select>';
        } elseif ($type === 'checkbox') {
            $out .= '<input type="checkbox" id="f-' . $name . '" name="' . $name . '" value="1"' . ($val ? ' checked' : '') . '>';
        } else {
            // Amounts are typed as text (decimal point, no browser rounding) and parsed on the server.
            $out .= '<input class="form-control" type="text" id="f-' . $name . '" name="' . $name . '" value="' . self::e($val) . '"' . $req . ($type === 'number' ? ' inputmode="decimal"' : '') . '>';
        }
        if (!empty($f['help'])) {
            $out .= '<span class="help-block">' . self::e(self::t($f['help'])) . '</span>';
        }
        return $out . '</div></div>';
    }

    /** Hidden inputs every form carries: CSRF token, action, the page to return to, and extra fixed values. @param array<string,mixed> $extra */
    private static function hidden(array $v, string $action, array $extra): string
    {
        $out = '<input type="hidden" name="csrf" value="' . self::e($v['csrf'] ?? '') . '">'
            . '<input type="hidden" name="action" value="' . self::e($action) . '">'
            . '<input type="hidden" name="' . Request::PAGE_PARAM . '" value="' . self::e($v['page'] ?? '') . '">';
        foreach ($extra as $k => $val) {
            $out .= '<input type="hidden" name="' . self::e($k) . '" value="' . self::e($val) . '">';
        }
        return $out;
    }

    /** @param mixed $cell @param array<string,mixed> $v */
    private static function cell($cell, array $v): string
    {
        if (!is_array($cell)) {
            return self::e($cell);
        }
        if (isset($cell['money'])) {
            return '<span class="mh-money">' . self::e(Money::format((int) $cell['money'], (string) $cell['currency'])) . '</span>';
        }
        if (isset($cell['link'])) {
            $l = $cell['link'];
            return '<a href="' . self::e(self::url((string) $v['base'], (string) ($l['portal'] ?? $v['portal']), (string) $l['page'], $l['params'] ?? [])) . '">' . self::e($cell['text']) . '</a>';
        }
        if (isset($cell['badge'])) {
            return '<span class="label label-' . self::e($cell['level'] ?? 'default') . ' mh-badge">' . self::e(self::t($cell['badge'])) . '</span>';
        }
        if (isset($cell['button'])) {
            return '<form method="post" class="mh-inline-form" action="' . self::e(self::url((string) $v['base'], (string) $v['portal'])) . '">'
                . self::hidden($v, (string) $cell['action'], $cell['fields'] ?? [])
                . '<button type="submit" class="btn btn-xs btn-' . self::e($cell['level'] ?? 'default') . '">' . self::e(self::t($cell['button'])) . '</button></form>';
        }
        return '';
    }

    private static function notice(string $level, string $text): string
    {
        return '<div class="alert alert-' . self::e($level) . ' mh-notice" role="alert">' . self::e(self::t($text)) . '</div>';
    }

    /**
     * Plain-data version of a cell for the JSON representation of a page.
     * @param mixed $cell
     * @return mixed
     */
    public static function plain($cell)
    {
        if (!is_array($cell)) {
            return $cell;
        }
        if (isset($cell['money'])) {
            return ['minor' => (int) $cell['money'], 'currency' => (string) $cell['currency'], 'display' => Money::format((int) $cell['money'], (string) $cell['currency'])];
        }
        if (isset($cell['link'])) {
            return ['text' => $cell['text'], 'portal' => $cell['link']['portal'] ?? null, 'page' => $cell['link']['page'], 'params' => $cell['link']['params'] ?? new \stdClass()];
        }
        if (isset($cell['badge'])) {
            return $cell['badge'];
        }
        if (isset($cell['button'])) {
            return ['button' => $cell['button'], 'action' => $cell['action'], 'fields' => $cell['fields'] ?? new \stdClass()];
        }
        return null;
    }
}
