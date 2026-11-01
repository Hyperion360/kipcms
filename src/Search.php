<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * The two safe edges around FTS5: user text in (matchExpression) and
 * snippet text out (mark).
 */
final class Search
{
    /** Private-use characters: they stand in for <mark> inside snippet() output and cannot be typed as markup. */
    public const MARK_OPEN = "\u{E000}";
    public const MARK_CLOSE = "\u{E001}";
    public const MAX_TERMS = 8;

    /**
     * Turns free text into an FTS5 MATCH expression: letters and digits only,
     * each word quoted, all words required. Anything else in the input
     * (quotes, operators, column filters) is dropped before it can reach the
     * FTS5 grammar. Null when no word is left.
     */
    public static function matchExpression(string $term): ?string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $term, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || $words === []) {
            return null;
        }
        $quoted = array_map(static fn(string $w): string => '"' . $w . '"', array_slice($words, 0, self::MAX_TERMS));
        return implode(' ', $quoted);
    }

    /**
     * Snippet text to safe HTML: escape everything first, then turn the
     * delimiter characters into <mark> tags. Delimiters that arrive unpaired
     * (the page text itself contained one) are dropped, so the output can
     * never carry an unclosed or attacker-shaped tag.
     */
    public static function mark(string $snippet): string
    {
        $escaped = htmlspecialchars($snippet, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $marked = preg_replace('/\x{E000}([^\x{E000}\x{E001}]*)\x{E001}/u', '<mark>$1</mark>', $escaped) ?? '';
        return str_replace([self::MARK_OPEN, self::MARK_CLOSE], '', $marked);
    }
}
