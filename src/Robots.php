<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Cms\Site\Urls;

/** robots.txt: crawl everything and point at the sitemap by absolute URL. */
final class Robots
{
    public static function txt(string $baseUrl, ?Urls $urls = null): string
    {
        $base = rtrim($baseUrl, '/');
        $out = "User-agent: *\nAllow: /\n";
        $sitemap = ($urls ?? new Urls())->sitemap();
        return $base === '' || $sitemap === null ? $out : $out . "\nSitemap: $base$sitemap\n";
    }
}
