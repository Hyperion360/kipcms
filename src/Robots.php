<?php
declare(strict_types=1);

namespace Kip\Cms;

/** robots.txt: crawl everything and point at the sitemap by absolute URL. */
final class Robots
{
    public static function txt(string $baseUrl): string
    {
        $base = rtrim($baseUrl, '/');
        $out = "User-agent: *\nAllow: /\n";
        return $base === '' ? $out : $out . "\nSitemap: $base/sitemap.xml\n";
    }
}
