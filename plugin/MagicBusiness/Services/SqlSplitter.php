<?php

namespace MagicBusiness\Services;

/**
 * Splits an SQL script into single statements.
 *
 * AVideo's own plugin scripts are split naively (PluginAbstract::updateScript() uses
 * explode(";")), which breaks on semicolons inside strings. This splitter understands
 * '..' ".." `..` quoting (with backslash and doubled-quote escapes), -- / # / block
 * comments and ignores empty statements. It does NOT support the DELIMITER command
 * (not needed: no stored programs in this plugin).
 */
final class SqlSplitter
{
    /** @return string[] */
    public static function split(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $len = strlen($sql);
        $quote = null; // ' " or `
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            if ($quote !== null) {
                $buffer .= $c;
                if ($c === '\\' && $quote !== '`' && $next !== '') {
                    $buffer .= $next;
                    $i++;
                } elseif ($c === $quote) {
                    if ($next === $quote) { // doubled quote = escaped quote
                        $buffer .= $next;
                        $i++;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }

            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
                $buffer .= $c;
                continue;
            }
            // -- comment (MySQL requires whitespace/control after the dashes) or # comment
            if (($c === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) || $c === '#') {
                $eol = strpos($sql, "\n", $i);
                if ($eol === false) {
                    break;
                }
                $i = $eol - 1; // newline itself is kept by the loop
                continue;
            }
            if ($c === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 1;
                continue;
            }
            if ($c === ';') {
                self::push($statements, $buffer);
                $buffer = '';
                continue;
            }
            $buffer .= $c;
        }
        self::push($statements, $buffer);
        return $statements;
    }

    private static function push(array &$statements, string $buffer): void
    {
        $buffer = trim($buffer);
        if ($buffer !== '') {
            $statements[] = $buffer;
        }
    }
}
