<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Cms\Seo\Xml;
use Kip\Cms\Site\Urls;

/**
 * sitemap.xml from Query::sitemapRows(). Pure: rows in, XML out. Only
 * published, non-noindex content reaches the rows (the query filters), so
 * drafts, scheduled posts and noindex pages are absent by construction.
 * `lastmod` is the document's updated_at, falling back to published_at, in
 * the site timezone. A single file holds up to 50,000 URLs (protocol limit);
 * a sitemap index for larger sites is not part of v1.
 */
final class Sitemap
{
    /**
     * @param list<array<string, mixed>> $rows
     */
    public static function xml(array $rows, string $baseUrl, string $timezone = 'UTC', ?Urls $urls = null): string
    {
        $urls ??= new Urls();
        $base = rtrim($baseUrl, '/');
        $entries = [];
        $newest = '';
        foreach ($rows as $r) {
            $s = static fn(string $k): string => is_scalar($r[$k] ?? null) ? (string) $r[$k] : '';
            $path = match ($s('kind')) {
                'content' => match ($s('a')) {
                    'post' => $urls->post($s('b')),
                    'docs' => $urls->doc($s('c'), $s('b')),
                    default => $urls->page($s('b')),
                },
                'tag' => $urls->tag($s('a')),
                'author' => $urls->author($s('a')),
                default => null,
            };
            if ($path === null) {
                continue;
            }
            $pub = $s('pub');
            $newest = max($newest, $pub);
            $mod = $s('lastmod') !== '' ? Iso8601::inZone($s('lastmod'), $timezone) : null;
            $mod ??= $pub !== '' ? Iso8601::inZone($pub, $timezone) : null;
            $entries[$base . $path] = $mod;
        }
        $home = $newest !== '' ? Iso8601::inZone($newest, $timezone) : null;
        $homePath = $urls->home();
        $entries = ($homePath === null ? [] : [$base . $homePath => $home]) + $entries;
        ksort($entries, SORT_STRING);

        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($entries as $loc => $mod) {
            $out .= '  <url><loc>' . Xml::text($loc) . '</loc>' . ($mod !== null ? '<lastmod>' . Xml::text($mod) . '</lastmod>' : '') . "</url>\n";
        }
        return $out . "</urlset>\n";
    }
}
