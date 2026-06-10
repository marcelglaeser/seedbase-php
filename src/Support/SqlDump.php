<?php

declare(strict_types=1);

namespace Seedbase\Support;

/**
 * Splits a SQL dump into individual statements so they can be executed one by
 * one. Running a whole multi-statement dump through a single PDO::exec call
 * silently swallows errors after the first statement on MySQL; executing each
 * statement separately restores proper error reporting.
 *
 * The scanner respects single-quoted string literals ('' and backslash
 * escapes), as well as `-- ` line comments and block comments, so semicolons
 * inside those do not split a statement.
 */
final class SqlDump
{
    /**
     * @return list<string> Non-empty statements, without their trailing semicolon.
     */
    public static function split(string $sql): array
    {
        $statements = [];
        $current = '';
        $len = strlen($sql);
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];

            if ($ch === "'") {
                $current .= $ch;
                $i++;
                while ($i < $len) {
                    $c = $sql[$i];
                    $current .= $c;
                    if ($c === '\\' && $i + 1 < $len) {
                        $current .= $sql[$i + 1];
                        $i += 2;
                        continue;
                    }
                    if ($c === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") {
                            $current .= $sql[$i + 1];
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }
                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $current .= $sql[$i];
                    $i++;
                }
                continue;
            }

            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $current .= '/*';
                $i += 2;
                while ($i < $len && !($sql[$i] === '*' && $i + 1 < $len && $sql[$i + 1] === '/')) {
                    $current .= $sql[$i];
                    $i++;
                }
                if ($i < $len) {
                    $current .= '*/';
                    $i += 2;
                }
                continue;
            }

            if ($ch === ';') {
                $statements[] = $current;
                $current = '';
                $i++;
                continue;
            }

            $current .= $ch;
            $i++;
        }

        if (trim($current) !== '') {
            $statements[] = $current;
        }

        $out = [];
        foreach ($statements as $stmt) {
            $cleaned = self::stripLeadingComments($stmt);
            if ($cleaned !== '') {
                $out[] = $cleaned;
            }
        }

        return $out;
    }

    /**
     * Drop leading blank and `--` comment lines (e.g. the dump header) so each
     * returned statement starts at its actual SQL.
     */
    private static function stripLeadingComments(string $stmt): string
    {
        $kept = [];
        $started = false;
        foreach (preg_split('/\r?\n/', $stmt) ?: [] as $line) {
            if (!$started) {
                $trimmed = trim($line);
                if ($trimmed === '' || strpos($trimmed, '--') === 0) {
                    continue;
                }
                $started = true;
            }
            $kept[] = $line;
        }

        return trim(implode("\n", $kept));
    }
}
