<?php

namespace MagicBusiness\Controllers\Portal;

use MagicBusiness\Services\Money;

/**
 * The only place that turns a portal view model into HTML. Every value that reaches the page goes through e()
 * (htmlspecialchars, quotes included); URLs are assembled here from page names (safe identifiers) and url-encoded
 * parameters, never from free text. Cells are plain scalars or one of: money, link, badge, button (see Portal helpers).
 */
final class Html
{
    public static function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Address of a portal page. @param array<string,scalar> $params */
    public static function url(string $base, string $portal, ?string $page = null, array $params = []): string
    {
        $query = $page === null ? [] : [Request::PAGE_PARAM => $page];
        return rtrim($base, '/') . '/plugin/MagicBusiness/view/' . rawurlencode($portal) . '/index.php' . ($query + $params ? '?' . http_build_query($query + $params, '', '&', PHP_QUERY_RFC3986) : '');
    }

    /**
     * Inner HTML of a page (the front controller puts it inside AVideo's layout).
     * @param array<string,mixed> $v view model
     */
    public static function page(array $v): string
    {
        $base = (string) ($v['base'] ?? '');
        $portal = (string) ($v['portal'] ?? '');
        $out = '<div class="container-fluid mh-portal" id="mh-portal-' . self::e($portal) . '" style="padding-top:20px">';
        $out .= '<ul class="nav nav-pills" style="margin-bottom:15px">';
        foreach ($v['nav'] ?? [] as $n) {
            $out .= '<li' . (!empty($n['active']) ? ' class="active"' : '') . '><a href="' . self::e(self::url($base, $portal, $n['page'])) . '">' . self::e($n['label']) . '</a></li>';
        }
        foreach ($v['portals'] ?? [] as $p) {
            $out .= '<li class="pull-right"><a href="' . self::e(self::url($base, $p['portal'])) . '">' . self::e($p['label']) . '</a></li>';
        }
        $out .= '</ul>';
        $out .= '<h3>' . self::e($v['title'] ?? '') . '</h3>';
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
        $title = isset($b['title']) && $b['title'] !== '' ? '<h4>' . self::e($b['title']) . '</h4>' : '';
        switch ($b['type'] ?? '') {
            case 'notice':
                return self::notice((string) $b['level'], (string) $b['text']);
            case 'text':
                return '<p class="mh-text">' . self::e($b['text']) . '</p>';
            case 'kv':
                $rows = '';
                foreach ($b['rows'] as $r) {
                    $rows .= '<tr><th style="width:30%">' . self::e($r[0]) . '</th><td>' . self::cell($r[1], $v) . '</td></tr>';
                }
                return $title . '<table class="table table-condensed" id="kv-' . $id . '"><tbody>' . $rows . '</tbody></table>';
            case 'table':
                return $title . self::table($b, $v);
            case 'form':
                return $title . self::form($b, $v);
            case 'filter':
                return self::filter($b, $v);
            case 'pager':
                $p = (int) $b['p'];
                $link = static function (int $to, string $label) use ($b, $v): string {
                    return '<a class="btn btn-default btn-xs" href="' . self::e(self::url((string) $v['base'], (string) $v['portal'], (string) $b['page'], ['p' => $to] + $b['params'])) . '">' . self::e($label) . '</a> ';
                };
                return '<p class="mh-pager">' . ($p > 1 ? $link($p - 1, 'Previous') : '') . 'Page ' . $p . ' ' . (!empty($b['hasNext']) ? $link($p + 1, 'Next') : '') . '</p>';
        }
        return '';
    }

    /** @param array<string,mixed> $b @param array<string,mixed> $v */
    private static function table(array $b, array $v): string
    {
        $id = self::e($b['id'] ?? '');
        if (!$b['rows']) {
            return '<p class="text-muted" id="tbl-' . $id . '">' . self::e($b['empty'] ?? 'Nothing to show.') . '</p>';
        }
        $out = '<div class="table-responsive"><table class="table table-condensed table-striped" id="tbl-' . $id . '"><thead><tr>';
        foreach ($b['columns'] as $label) {
            $out .= '<th>' . self::e($label) . '</th>';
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
        return $out . '<div class="form-group"><div class="col-sm-offset-3 col-sm-9"><button type="submit" class="btn btn-' . self::e($b['level'] ?? 'primary') . '">' . self::e($b['submit']) . '</button></div></div></form>';
    }

    /** A GET search form above a list. @param array<string,mixed> $b @param array<string,mixed> $v */
    private static function filter(array $b, array $v): string
    {
        $out = '<form method="get" class="form-inline mh-filter" id="filter-' . self::e($b['id'] ?? '') . '" action="' . self::e(self::url((string) $v['base'], (string) $v['portal'])) . '" style="margin-bottom:10px">'
            . '<input type="hidden" name="' . Request::PAGE_PARAM . '" value="' . self::e($b['page']) . '">';
        foreach ($b['fields'] as $f) {
            $name = self::e($f['name']);
            $out .= '<label for="q-' . $name . '" style="margin-right:4px">' . self::e($f['label']) . '</label> ';
            if (($f['type'] ?? 'text') === 'select') {
                $out .= '<select class="form-control" id="q-' . $name . '" name="' . $name . '" style="margin-right:10px">';
                foreach ($f['options'] as $ov => $ol) {
                    $out .= '<option value="' . self::e($ov) . '"' . ((string) $ov === (string) ($f['value'] ?? '') ? ' selected' : '') . '>' . self::e($ol) . '</option>';
                }
                $out .= '</select> ';
            } else {
                $out .= '<input class="form-control" type="text" id="q-' . $name . '" name="' . $name . '" value="' . self::e($f['value'] ?? '') . '" style="margin-right:10px"> ';
            }
        }
        return $out . '<button type="submit" class="btn btn-default">Filter</button></form>';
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
        $out = '<div class="form-group"><label class="col-sm-3 control-label" for="f-' . $name . '">' . self::e($f['label'] ?? $f['name']) . '</label><div class="col-sm-9">';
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
            $out .= '<span class="help-block">' . self::e($f['help']) . '</span>';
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
            return '<span class="label label-' . self::e($cell['level'] ?? 'default') . '">' . self::e($cell['badge']) . '</span>';
        }
        if (isset($cell['button'])) {
            return '<form method="post" style="display:inline" action="' . self::e(self::url((string) $v['base'], (string) $v['portal'])) . '">'
                . self::hidden($v, (string) $cell['action'], $cell['fields'] ?? [])
                . '<button type="submit" class="btn btn-xs btn-' . self::e($cell['level'] ?? 'default') . '">' . self::e($cell['button']) . '</button></form>';
        }
        return '';
    }

    private static function notice(string $level, string $text): string
    {
        return '<div class="alert alert-' . self::e($level) . ' mh-notice" role="alert">' . self::e($text) . '</div>';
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
