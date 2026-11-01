<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Listing page addresses. Page one is the listing itself ("/blog"), page N is a path
 * ("/blog/page/3", "/page/3" for the home feed). The dynamic site and the static export both
 * use these, so a link and the file it points at cannot drift apart.
 */
final class Pagination
{
    public const MAX = 10_000;

    public static function url(string $base, int $page): string
    {
        $base = $base === '/' ? '' : rtrim($base, '/');
        if ($page <= 1) {
            return $base === '' ? '/' : $base;
        }
        return $base . '/page/' . $page;
    }

    /** The page number a route segment spells, or null when it is not a plain positive integer in range. */
    public static function parse(string $raw): ?int
    {
        if (!ctype_digit($raw) || strlen($raw) > 5) {
            return null;
        }
        $n = (int) $raw;
        return $n >= 1 && $n <= self::MAX ? $n : null;
    }
}
