<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Heading anchors and the table of contents for a docs page. Pure, and applied when the
 * page is rendered: the stored HTML is untouched, so ids always match the current rule.
 *
 * Every h2-h6 gets an id built from its text (slug, then -2, -3 for repeats). The h1 is the
 * page title and is left alone. The list covers h2-h3 unless the page says otherwise with
 * `docs.toc`: false hides it, "h2" or "h2-h4" changes the depth.
 */
final class DocsToc
{
    public const DEFAULT_RANGE = [2, 3];

    /**
     * @return array{html: string, toc: list<array{level: int, id: string, text: string}>}
     */
    public static function build(string $html, mixed $spec): array
    {
        $range = self::range($spec);
        $seen = [];
        $toc = [];
        $out = preg_replace_callback('#<h([2-6])>(.*?)</h\1>#s', static function (array $m) use (&$seen, &$toc, $range): string {
            $level = (int) $m[1];
            $text = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $base = Document::slugify($text);
            $base = $base === '' ? 'section' : $base;
            $id = $base;
            for ($n = 2; isset($seen[$id]); $n++) {
                $id = $base . '-' . $n;
            }
            $seen[$id] = true;
            if ($range !== null && $level >= $range[0] && $level <= $range[1]) {
                $toc[] = ['level' => $level, 'id' => $id, 'text' => $text];
            }
            return '<h' . $level . ' id="' . $id . '">' . $m[2] . '</h' . $level . '>';
        }, $html);
        return ['html' => $out ?? $html, 'toc' => $toc];
    }

    /** @return array{int, int}|null null when the list is switched off */
    private static function range(mixed $spec): ?array
    {
        if ($spec === false) {
            return null;
        }
        if (is_string($spec) && preg_match('/^h([2-6])(?:-h([2-6]))?$/D', strtolower(trim($spec)), $m) === 1) {
            $lo = (int) $m[1];
            $hi = isset($m[2]) ? (int) $m[2] : $lo;
            return $lo <= $hi ? [$lo, $hi] : [$hi, $lo];
        }
        return self::DEFAULT_RANGE;
    }
}
