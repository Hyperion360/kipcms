<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Cms\Site\Urls;

/**
 * Orders the docs sidebar and derives prev/next links. Pure: takes the rows
 * the single docs query returns and never touches the database.
 *
 * Ordering rules: a section takes the smallest `order` among its pages;
 * sections and pages with no `order` sink below ordered ones; ties break by
 * name (section) or slug (page).
 */
final class DocsNav
{
    /**
     * @param list<array<string, mixed>> $rows each with slug, title, section, order (int or null)
     * @return list<array{section: string, label: string, pages: list<array{slug: string, title: string, section: string, order: int|null}>}>
     */
    public static function sections(array $rows): array
    {
        $bySection = [];
        foreach ($rows as $r) {
            $order = $r['order'] ?? null;
            $page = [
                'slug' => (string) ($r['slug'] ?? ''),
                'title' => (string) ($r['title'] ?? ''),
                'section' => (string) ($r['section'] ?? ''),
                'order' => is_int($order) ? $order : (is_float($order) ? (int) $order : null),
            ];
            $bySection[$page['section']][] = $page;
        }
        $out = [];
        foreach ($bySection as $section => $pages) {
            usort($pages, static fn(array $a, array $b): int => self::rank($a['order'], $b['order']) ?: strcmp($a['slug'], $b['slug']));
            $min = null;
            foreach ($pages as $p) {
                if ($p['order'] !== null && ($min === null || $p['order'] < $min)) {
                    $min = $p['order'];
                }
            }
            $out[] = ['section' => (string) $section, 'label' => ucfirst(str_replace(['-', '_'], ' ', (string) $section)), 'pages' => $pages, 'min' => $min];
        }
        usort($out, static fn(array $a, array $b): int => self::rank($a['min'], $b['min']) ?: strcmp($a['section'], $b['section']));
        return array_map(static fn(array $s): array => ['section' => $s['section'], 'label' => $s['label'], 'pages' => $s['pages']], $out);
    }

    /**
     * Previous and next link across section boundaries, with the page's own overrides applied.
     *
     * The override chain, per side (prev shown; next works the same):
     *   prev: false              removes the link
     *   prev: "Back to basics"   keeps the computed target, replaces its label
     *   prev_link + prev_label   fabricates a link (label defaults to the link); wins over the two above
     * A fabricated link must be a site path or an http(s) URL; anything else is ignored.
     * Frontmatter allows one nesting level, so the link and label are sibling keys, not a nested map.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $docs the page's `docs` frontmatter map
     * @return array{prev: array{href: string, label: string, slug: string, title: string, section: string}|null, next: array{href: string, label: string, slug: string, title: string, section: string}|null}
     */
    public static function neighbors(array $rows, string $section, string $slug, array $docs = [], ?Urls $urls = null): array
    {
        $flat = [];
        foreach (self::sections($rows) as $s) {
            foreach ($s['pages'] as $p) {
                $flat[] = $p;
            }
        }
        $found = ['prev' => null, 'next' => null];
        foreach ($flat as $i => $p) {
            if ($p['section'] === $section && $p['slug'] === $slug) {
                $found = ['prev' => $flat[$i - 1] ?? null, 'next' => $flat[$i + 1] ?? null];
                break;
            }
        }
        return ['prev' => self::side('prev', $found['prev'], $docs, $urls ?? new Urls()), 'next' => self::side('next', $found['next'], $docs, $urls ?? new Urls())];
    }

    /**
     * @param array{slug: string, title: string, section: string, order: int|null}|null $page
     * @param array<string, mixed> $docs
     * @return array{href: string, label: string, slug: string, title: string, section: string}|null
     */
    private static function side(string $side, ?array $page, array $docs, Urls $urls): ?array
    {
        $link = $docs[$side . '_link'] ?? null;
        if (is_string($link) && self::safeLink($link)) {
            $label = $docs[$side . '_label'] ?? null;
            return ['href' => $link, 'label' => is_string($label) && trim($label) !== '' ? trim($label) : $link, 'slug' => '', 'title' => '', 'section' => ''];
        }
        $setting = $docs[$side] ?? null;
        if ($setting === false || $page === null) {
            return null;
        }
        $label = is_string($setting) && trim($setting) !== '' ? trim($setting) : $page['title'];
        return ['href' => $urls->doc($page['section'], $page['slug']) ?? '/docs/' . $page['section'] . '/' . $page['slug'], 'label' => $label] + $page;
    }

    private static function safeLink(string $link): bool
    {
        return preg_match('#^(/(?!/)[^\s]*|https?://[^\s]+)$#D', $link) === 1;
    }

    /** Ordered before unordered; smaller before larger. */
    private static function rank(?int $a, ?int $b): int
    {
        if ($a === null || $b === null) {
            return ($a === null ? 1 : 0) - ($b === null ? 1 : 0);
        }
        return $a <=> $b;
    }
}
