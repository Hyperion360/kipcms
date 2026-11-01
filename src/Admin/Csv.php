<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

/**
 * CSV for spreadsheet export. Two protections on every cell:
 * - Formula injection: a cell that starts with = + - @ tab or carriage return would be run as a
 *   formula by Excel, Sheets or Numbers, so it gets a leading apostrophe.
 * - Quoting: every cell is wrapped in double quotes and inner quotes are doubled (RFC 4180), so
 *   commas, quotes and line breaks cannot break out of their cell.
 */
final class Csv
{
    public static function cell(string $value): string
    {
        if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
            $value = "'" . $value;
        }
        return '"' . str_replace('"', '""', $value) . '"';
    }

    /** @param list<string> $cells */
    public static function row(array $cells): string
    {
        return implode(',', array_map(self::cell(...), $cells)) . "\r\n";
    }
}
