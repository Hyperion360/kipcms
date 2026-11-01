<?php
declare(strict_types=1);

namespace Kip\Cms\Seo;

/**
 * The meta and link tags of a page head: description, canonical, robots,
 * Open Graph and Twitter card. A pure function of an array, so tests assert
 * the exact tag set per page type. Every value is HTML-escaped here; callers
 * pass plain text. Output is deterministic (no clock, no randomness), which
 * keeps a cached page byte-identical across hits.
 *
 * Input keys, all optional strings except noindex:
 *   site_name, title (no site suffix), description,
 *   canonical (absolute URL; empty omits canonical, og:url and the tags that need it),
 *   noindex (bool), type ("website" or "article"), image (absolute URL),
 *   published and modified (ISO 8601, article only).
 */
final class Meta
{
    /** @param array<string, mixed> $m */
    public static function tags(array $m): string
    {
        $str = static fn(string $k): string => is_string($m[$k] ?? null) ? $m[$k] : '';
        $title = $str('title');
        $description = $str('description');
        $canonical = $str('canonical');
        $image = $str('image');
        $article = $str('type') === 'article';

        $out = [];
        if ($description !== '') {
            $out[] = self::meta('name', 'description', $description);
        }
        if ($canonical !== '') {
            $out[] = '<link rel="canonical" href="' . self::e($canonical) . '">';
        }
        if (($m['noindex'] ?? false) === true) {
            $out[] = self::meta('name', 'robots', 'noindex');
        }
        if ($title !== '') {
            $out[] = self::meta('property', 'og:title', $title);
        }
        if ($description !== '') {
            $out[] = self::meta('property', 'og:description', $description);
        }
        $out[] = self::meta('property', 'og:type', $article ? 'article' : 'website');
        if ($canonical !== '') {
            $out[] = self::meta('property', 'og:url', $canonical);
        }
        if ($str('site_name') !== '') {
            $out[] = self::meta('property', 'og:site_name', $str('site_name'));
        }
        if ($image !== '') {
            $out[] = self::meta('property', 'og:image', $image);
        }
        $out[] = self::meta('name', 'twitter:card', $image !== '' ? 'summary_large_image' : 'summary');
        if ($article) {
            foreach (['published' => 'article:published_time', 'modified' => 'article:modified_time'] as $key => $property) {
                if ($str($key) !== '') {
                    $out[] = self::meta('property', $property, $str($key));
                }
            }
        }
        return '  ' . implode("\n  ", $out) . "\n";
    }

    private static function meta(string $attr, string $name, string $content): string
    {
        return '<meta ' . $attr . '="' . $name . '" content="' . self::e($content) . '">';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
