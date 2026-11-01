<?php
declare(strict_types=1);

namespace Kip\Cms;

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
     * Previous and next page across section boundaries.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{prev: array{slug: string, title: string, section: string}|null, next: array{slug: string, title: string, section: string}|null}
     */
    public static function neighbors(array $rows, string $section, string $slug): array
    {
        $flat = [];
        foreach (self::sections($rows) as $s) {
            foreach ($s['pages'] as $p) {
                $flat[] = $p;
            }
        }
        foreach ($flat as $i => $p) {
            if ($p['section'] === $section && $p['slug'] === $slug) {
                return ['prev' => $flat[$i - 1] ?? null, 'next' => $flat[$i + 1] ?? null];
            }
        }
        return ['prev' => null, 'next' => null];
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
