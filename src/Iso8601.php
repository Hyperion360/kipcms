<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Strict ISO 8601 date/datetime handling for frontmatter timestamps.
 * Accepts YYYY-MM-DD or YYYY-MM-DDTHH:MM[:SS[.fff]][Z|+HH[:MM]]. A value
 * without an offset is read as UTC. Mixed-offset strings do not sort as text,
 * so the index stores toUtc() and orders by it.
 */
final class Iso8601
{
    public const UTC_FORMAT = 'Y-m-d\TH:i:s\Z';

    /** Normalized UTC string (sortable as text), or null when not valid ISO 8601. */
    public static function toUtc(string $value): ?string
    {
        $dt = self::parse($value);
        return $dt?->setTimezone(new \DateTimeZone('UTC'))->format(self::UTC_FORMAT);
    }

    public static function parse(string $value): ?\DateTimeImmutable
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|[+-]\d{2}(?::?\d{2})?)?)?$/D', $value, $m) !== 1) {
            return null;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $h = (int) ($m[4] ?? 0);
        $i = (int) ($m[5] ?? 0);
        $s = (int) ($m[6] ?? 0);
        if ($h > 23 || $i > 59 || $s > 59) {
            return null;
        }
        $off = $m[7] ?? 'Z';
        if ($off === 'Z') {
            $off = '+00:00';
        } else {
            $digits = str_replace(':', '', substr($off, 1));
            $oh = (int) substr($digits, 0, 2);
            $om = (int) substr($digits . '00', 2, 2);
            if ($oh > 23 || $om > 59) {
                return null;
            }
            $off = $off[0] . sprintf('%02d:%02d', $oh, $om);
        }
        $dt = \DateTimeImmutable::createFromFormat(
            'Y-m-d\TH:i:sP',
            sprintf('%04d-%02d-%02dT%02d:%02d:%02d%s', (int) $m[1], (int) $m[2], (int) $m[3], $h, $i, $s, $off),
        );
        return $dt === false ? null : $dt;
    }

    /**
     * The instant of a valid ISO 8601 value written in the given timezone
     * (RFC 3339 / ISO 8601 with offset), or null when the value is invalid.
     * An unknown timezone name falls back to UTC.
     */
    public static function inZone(string $value, string $timezone): ?string
    {
        $dt = self::parse($value);
        if ($dt === null) {
            return null;
        }
        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Exception) {
            $zone = new \DateTimeZone('UTC');
        }
        return $dt->setTimezone($zone)->format('c');
    }
}
