<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Cms\Seo\Xml;
use Kip\Cms\Site\Urls;

/**
 * rss.xml (RSS 2.0) from Query::rssPosts(). Pure: rows in, XML out. Item links
 * and guids are absolute. The body HTML travels escaped in content:encoded,
 * the summary in description. No clock is read: lastBuildDate is the newest
 * item's date, so the output only changes when content does.
 */
final class Feed
{
    /**
     * @param list<array<string, mixed>> $posts newest first
     */
    public static function rss(array $posts, string $baseUrl, string $title, string $description, string $timezone = 'UTC', ?Urls $urls = null): string
    {
        $urls ??= new Urls();
        $base = rtrim($baseUrl, '/');
        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Exception) {
            $zone = new \DateTimeZone('UTC');
        }
        $date = static function (string $utc) use ($zone): string {
            try {
                return (new \DateTimeImmutable($utc))->setTimezone($zone)->format(DATE_RSS);
            } catch (\Exception) {
                return '';
            }
        };

        $items = '';
        $last = '';
        foreach ($posts as $p) {
            $s = static fn(string $k): string => is_scalar($p[$k] ?? null) ? (string) $p[$k] : '';
            $path = $urls->post($s('slug'));
            if ($path === null) {
                continue;
            }
            $link = $base . $path;
            $pub = $s('published_at_utc') !== '' ? $date($s('published_at_utc')) : '';
            $last = $last === '' ? $pub : $last;
            $items .= "    <item>\n"
                . '      <title>' . Xml::text($s('title')) . "</title>\n"
                . '      <link>' . Xml::text($link) . "</link>\n"
                . '      <guid isPermaLink="true">' . Xml::text($link) . "</guid>\n"
                . ($pub !== '' ? '      <pubDate>' . $pub . "</pubDate>\n" : '')
                . ($s('author_name') !== '' ? '      <dc:creator>' . Xml::text($s('author_name')) . "</dc:creator>\n" : '')
                . ($s('summary') !== '' ? '      <description>' . Xml::text($s('summary')) . "</description>\n" : '')
                . '      <content:encoded>' . Xml::text($s('html')) . "</content:encoded>\n"
                . "    </item>\n";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/">' . "\n"
            . "  <channel>\n"
            . '    <title>' . Xml::text($title) . "</title>\n"
            . '    <link>' . Xml::text($base . ($urls->home() ?? '/')) . "</link>\n"
            . '    <description>' . Xml::text($description !== '' ? $description : $title) . "</description>\n"
            . '    <atom:link href="' . Xml::text($base . ($urls->feed() ?? '/rss.xml')) . '" rel="self" type="application/rss+xml"/>' . "\n"
            . ($last !== '' ? '    <lastBuildDate>' . $last . "</lastBuildDate>\n" : '')
            . $items
            . "  </channel>\n</rss>\n";
    }
}
