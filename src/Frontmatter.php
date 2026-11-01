<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Hand-written parser and serializer for the frontmatter YAML subset.
 *
 * Grammar: top-level `key: value` pairs; a value is a scalar (plain, "double"
 * or 'single' quoted, null, bool, int, float) or an inline list of scalars.
 * A key with no inline value may open one nesting level: a block list (scalars
 * or flat maps) or a flat map of scalars and inline lists. Anything deeper,
 * block scalars, anchors, tags and flow maps are rejected loudly with file and
 * line. Dates stay strings. Preservation is by value, not by byte.
 */
final class Frontmatter
{
    private const KEY = '[A-Za-z0-9_][A-Za-z0-9_.-]*';
    private const INT = '/^-?(0|[1-9][0-9]*)$/D';
    private const FLOAT = '/^-?(0|[1-9][0-9]*)\.[0-9]+$/D';
    private const DEEP_HINT = 'only one nesting level is supported; use an inline list like [a, b] for lists inside a map';

    /**
     * @return array<string, mixed>
     */
    public static function parse(string $yaml, string $file = '', int $firstLine = 1): array
    {
        $lines = self::tokenize($yaml, $file, $firstLine);
        $n = count($lines);
        $out = [];
        $i = 0;
        while ($i < $n) {
            [$no, $indent, $text] = $lines[$i];
            if ($indent !== 0) {
                throw new FrontmatterException('unexpected indent at top level', $file, $no, 'top-level keys start in column 1');
            }
            [$key, $rest] = self::splitKey($text, $no, $file);
            if (array_key_exists($key, $out)) {
                throw new FrontmatterException("duplicate key '$key'", $file, $no, 'each key may appear once');
            }
            $i++;
            if ($rest !== '') {
                $out[$key] = self::parseInline($rest, $no, $file);
                continue;
            }
            $j = $i;
            while ($j < $n && ($lines[$j][1] > 0 || preg_match('/^-(\s|$)/', $lines[$j][2]) === 1)) {
                $j++;
            }
            $children = array_slice($lines, $i, $j - $i);
            $i = $j;
            $out[$key] = $children === [] ? null : self::parseBlock($children, $file);
        }
        return $out;
    }

    /**
     * @param array<array-key, mixed> $meta
     */
    public static function serialize(array $meta): string
    {
        $out = '';
        foreach ($meta as $key => $value) {
            $k = self::key((string) $key);
            if (is_array($value) && $value !== [] && !self::isInlineList($value)) {
                $out .= "$k:\n" . self::serializeBlock($value, $k);
                continue;
            }
            $out .= "$k: " . self::scalarOrInline($value, $k) . "\n";
        }
        return $out;
    }

    /**
     * @return list<array{int, int, string}>
     */
    private static function tokenize(string $yaml, string $file, int $firstLine): array
    {
        $out = [];
        foreach (explode("\n", str_replace("\r\n", "\n", $yaml)) as $n => $line) {
            $no = $firstLine + $n;
            if (trim($line) === '' || preg_match('/^\s*#/', $line) === 1) {
                continue;
            }
            if (preg_match('/^ *\t/', $line) === 1) {
                throw new FrontmatterException('tab character in indentation', $file, $no, 'indent with spaces');
            }
            $indent = strlen($line) - strlen(ltrim($line, ' '));
            $out[] = [$no, $indent, rtrim(substr($line, $indent))];
        }
        return $out;
    }

    /**
     * @return array{string, string}
     */
    private static function splitKey(string $text, int $no, string $file): array
    {
        if (preg_match('/^(' . self::KEY . '):(?: +(.*))?$/D', $text, $m) !== 1) {
            throw new FrontmatterException("expected 'key: value', got '" . self::clip($text) . "'", $file, $no, 'keys use letters, digits, - and _; a space must follow the colon');
        }
        return [$m[1], $m[2] ?? ''];
    }

    /**
     * @param list<array{int, int, string}> $lines
     * @return array<array-key, mixed>
     */
    private static function parseBlock(array $lines, string $file): array
    {
        $base = $lines[0][1];
        $isList = preg_match('/^-(\s|$)/', $lines[0][2]) === 1;
        $n = count($lines);
        $out = [];
        $i = 0;
        if ($isList) {
            while ($i < $n) {
                [$no, $indent, $text] = $lines[$i];
                if ($indent !== $base || preg_match('/^-(?: +(.*))?$/D', $text, $m) !== 1) {
                    throw new FrontmatterException('expected a list item starting with "- "', $file, $no, 'do not mix list items and key: value lines under one key');
                }
                $item = $m[1] ?? '';
                if ($item === '') {
                    throw new FrontmatterException('empty list item or nested structure under a list item', $file, $no, self::DEEP_HINT);
                }
                $col = $base + (strlen($text) - strlen($item));
                $i++;
                if (preg_match('/^' . self::KEY . ':(?: |$)/', $item) === 1) {
                    $map = [];
                    [$k, $v] = self::splitKey($item, $no, $file);
                    $map[$k] = self::mapValue($v, $no, $file);
                    while ($i < $n && $lines[$i][1] > $base) {
                        [$cno, $cindent, $ctext] = $lines[$i];
                        if ($cindent !== $col) {
                            throw new FrontmatterException('inconsistent indentation inside list item', $file, $cno, "align keys with the first key of the item (column " . ($col + 1) . ')');
                        }
                        [$k, $v] = self::splitKey($ctext, $cno, $file);
                        if (array_key_exists($k, $map)) {
                            throw new FrontmatterException("duplicate key '$k'", $file, $cno);
                        }
                        $map[$k] = self::mapValue($v, $cno, $file);
                        $i++;
                    }
                    $out[] = $map;
                    continue;
                }
                if ($i < $n && $lines[$i][1] > $base) {
                    throw new FrontmatterException('unexpected indented line after list item', $file, $lines[$i][0], self::DEEP_HINT);
                }
                $val = self::parseInline($item, $no, $file);
                if (is_array($val)) {
                    throw new FrontmatterException('list inside a list is not supported', $file, $no, self::DEEP_HINT);
                }
                $out[] = $val;
            }
            return $out;
        }
        while ($i < $n) {
            [$no, $indent, $text] = $lines[$i];
            if ($indent !== $base) {
                throw new FrontmatterException('inconsistent indentation', $file, $no, 'keys of one map share the same indent');
            }
            if (preg_match('/^-(\s|$)/', $text) === 1) {
                throw new FrontmatterException('list item inside a map; a key cannot hold both a list and key: value lines', $file, $no);
            }
            [$k, $v] = self::splitKey($text, $no, $file);
            if (array_key_exists($k, $out)) {
                throw new FrontmatterException("duplicate key '$k'", $file, $no);
            }
            $i++;
            if ($v === '' && $i < $n && $lines[$i][1] > $base) {
                throw new FrontmatterException("key '$k' opens a deeper level: one nesting level is supported", $file, $no, self::DEEP_HINT);
            }
            $out[$k] = $v === '' ? null : self::parseInline($v, $no, $file);
        }
        return $out;
    }

    private static function mapValue(string $v, int $no, string $file): mixed
    {
        return $v === '' ? null : self::parseInline($v, $no, $file);
    }

    /**
     * @return scalar|list<scalar|null>|null
     */
    private static function parseInline(string $text, int $no, string $file): mixed
    {
        $c = $text[0];
        if ($c === '"' || $c === "'") {
            return self::quoted($text, $no, $file);
        }
        if ($c === '[') {
            return self::inlineList($text, $no, $file);
        }
        if ($c === '|' || $c === '>') {
            throw new FrontmatterException('block scalars (| and >) are not supported', $file, $no, 'write the value on one line in double quotes');
        }
        if ($c === '{') {
            throw new FrontmatterException('flow maps ({...}) are not supported', $file, $no, 'use an indented key: value block');
        }
        if ($c === '&' || $c === '*' || $c === '!') {
            throw new FrontmatterException('YAML anchors, aliases and tags are not supported', $file, $no, 'write the value out in full');
        }
        if ($c === '%' || $c === '@' || $c === '`') {
            throw new FrontmatterException("a plain value cannot start with '$c'", $file, $no, 'wrap the value in double quotes');
        }
        $plain = trim(preg_replace('/\s+#.*$/', '', $text) ?? $text);
        if (str_contains($plain, ': ') || str_ends_with($plain, ':')) {
            throw new FrontmatterException("plain value contains ':', wrap it in double quotes", $file, $no, 'title: "Part one: the start"');
        }
        return self::plain($plain);
    }

    private static function quoted(string $text, int $no, string $file): string
    {
        if ($text[0] === '"') {
            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"\s*(?:#.*)?$/sD', $text, $m) !== 1) {
                throw new FrontmatterException('unterminated or malformed double quote', $file, $no, 'close the quote and escape inner quotes as \\"');
            }
            $v = json_decode('"' . $m[1] . '"');
            if (!is_string($v)) {
                throw new FrontmatterException('unsupported escape sequence in double-quoted string', $file, $no, 'supported escapes: \\" \\\\ \\/ \\b \\f \\n \\r \\t \\uXXXX');
            }
            return $v;
        }
        if (preg_match("/^'((?:[^']|'')*)'\\s*(?:#.*)?$/sD", $text, $m) !== 1) {
            throw new FrontmatterException('unterminated single quote', $file, $no, "close the quote; write an apostrophe as ''");
        }
        return str_replace("''", "'", $m[1]);
    }

    /**
     * @return list<scalar|null>
     */
    private static function inlineList(string $text, int $no, string $file): array
    {
        $len = strlen($text);
        $i = 1;
        $items = [];
        $closed = false;
        while ($i < $len) {
            while ($i < $len && $text[$i] === ' ') {
                $i++;
            }
            if ($i < $len && $text[$i] === ']') {
                $closed = true;
                $i++;
                break;
            }
            if ($i >= $len) {
                break;
            }
            $c = $text[$i];
            if ($c === '[' || $c === '{') {
                throw new FrontmatterException('nested lists or maps inside an inline list are not supported', $file, $no, self::DEEP_HINT);
            }
            if ($c === '"' || $c === "'") {
                $end = $i + 1;
                while ($end < $len) {
                    if ($c === '"' && $text[$end] === '\\') {
                        $end += 2;
                        continue;
                    }
                    if ($text[$end] === $c) {
                        if ($c === "'" && ($text[$end + 1] ?? '') === "'") {
                            $end += 2;
                            continue;
                        }
                        break;
                    }
                    $end++;
                }
                if ($end >= $len) {
                    throw new FrontmatterException('unterminated quote inside inline list', $file, $no);
                }
                $items[] = self::quoted(substr($text, $i, $end - $i + 1), $no, $file);
                $i = $end + 1;
            } else {
                $end = $i;
                while ($end < $len && $text[$end] !== ',' && $text[$end] !== ']') {
                    $end++;
                }
                $tok = trim(substr($text, $i, $end - $i));
                if (str_contains($tok, ': ') || $tok === '') {
                    throw new FrontmatterException('empty or malformed item in inline list', $file, $no, 'items are separated by commas; quote items that contain special characters');
                }
                $items[] = self::plain($tok);
                $i = $end;
            }
            while ($i < $len && $text[$i] === ' ') {
                $i++;
            }
            if ($i < $len && $text[$i] === ',') {
                $i++;
            }
        }
        if (!$closed) {
            throw new FrontmatterException('unclosed inline list, missing ]', $file, $no);
        }
        $tail = trim(substr($text, $i));
        if ($tail !== '' && $tail[0] !== '#') {
            throw new FrontmatterException('unexpected text after inline list', $file, $no);
        }
        return $items;
    }

    private static function plain(string $s): int|float|bool|string|null
    {
        if ($s === '' || $s === '~' || in_array($s, ['null', 'Null', 'NULL'], true)) {
            return null;
        }
        if (in_array($s, ['true', 'True', 'TRUE'], true)) {
            return true;
        }
        if (in_array($s, ['false', 'False', 'FALSE'], true)) {
            return false;
        }
        if (preg_match(self::INT, $s) === 1 && (string) (int) $s === $s) {
            return (int) $s;
        }
        if (preg_match(self::FLOAT, $s) === 1) {
            return (float) $s;
        }
        return $s;
    }

    private static function clip(string $s): string
    {
        return strlen($s) > 40 ? substr($s, 0, 40) . '...' : $s;
    }

    // ---- serializer ----

    private static function key(string $k): string
    {
        if (preg_match('/^' . self::KEY . '$/D', $k) !== 1) {
            throw new \InvalidArgumentException("frontmatter key '$k' is outside the supported grammar");
        }
        return $k;
    }

    /**
     * @param array<array-key, mixed> $a
     */
    private static function isInlineList(array $a): bool
    {
        if (!array_is_list($a)) {
            return false;
        }
        foreach ($a as $v) {
            if (is_array($v)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function serializeBlock(array $value, string $path): string
    {
        $out = '';
        if (array_is_list($value)) {
            foreach ($value as $item) {
                if (!is_array($item)) {
                    $out .= '  - ' . self::scalar($item, $path) . "\n";
                    continue;
                }
                if ($item === [] || array_is_list($item)) {
                    throw new \InvalidArgumentException("'$path' nests deeper than the supported grammar");
                }
                $first = true;
                foreach ($item as $k => $v) {
                    $out .= ($first ? '  - ' : '    ') . self::key((string) $k) . ': ' . self::scalarOrInline($v, "$path.$k") . "\n";
                    $first = false;
                }
            }
            return $out;
        }
        foreach ($value as $k => $v) {
            $out .= '  ' . self::key((string) $k) . ': ' . self::scalarOrInline($v, "$path.$k") . "\n";
        }
        return $out;
    }

    private static function scalarOrInline(mixed $v, string $path): string
    {
        if (is_array($v)) {
            if (!self::isInlineList($v)) {
                throw new \InvalidArgumentException("'$path' nests deeper than the supported grammar");
            }
            return '[' . implode(', ', array_map(static fn($x) => self::scalar($x, $path), $v)) . ']';
        }
        return self::scalar($v, $path);
    }

    private static function scalar(mixed $v, string $path): string
    {
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            $s = var_export($v, true);
            if (preg_match(self::FLOAT, $s) !== 1) {
                throw new \InvalidArgumentException("float at '$path' cannot be represented");
            }
            return $s;
        }
        if (!is_string($v)) {
            throw new \InvalidArgumentException("unsupported value type at '$path'");
        }
        if (
            preg_match('/^[A-Za-z0-9][A-Za-z0-9 _.\/@+:-]*$/D', $v) === 1
            && !str_contains($v, ': ') && !str_ends_with($v, ':') && !str_ends_with($v, ' ')
            && self::plain($v) === $v
        ) {
            return $v;
        }
        $q = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($q === false) {
            throw new \InvalidArgumentException("string at '$path' is not valid UTF-8");
        }
        return $q;
    }
}
