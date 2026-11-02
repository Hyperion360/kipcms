<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * CommonMark-subset renderer and sanitizer: the single path from body bytes to
 * HTML. Raw HTML is never passed through; it is encoded as text. Output uses
 * only: p, h1-h6, ul, ol, li, a, strong, em, blockquote, code, pre, img, hr, br,
 * and for pipe tables div, table, thead, tbody, tr, th, td. Table alignment is a class
 * name (align-left, align-center, align-right), never an inline style.
 * Links allow http, https, mailto and relative targets. Images are limited to
 * site media paths and data:image png/jpeg/gif/webp. Anything else degrades to
 * its text.
 */
final class Markdown
{
    private readonly string $mediaPrefix;

    /**
     * @param string $mediaPrefix site path under which uploaded media is served
     * @param string $siteOrigin  optional origin (https://example.com) whose media URLs are also accepted
     */
    public function __construct(string $mediaPrefix = '/media/', private readonly string $siteOrigin = '')
    {
        $this->mediaPrefix = '/' . trim($mediaPrefix, '/') . '/';
    }

    public function render(string $markdown): string
    {
        $md = str_replace(["\r\n", "\r"], "\n", $markdown);
        $md = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $md) ?? '';
        $lines = [];
        $raw = explode("\n", $md);
        if (end($raw) === '') {
            array_pop($raw);
        }
        foreach ($raw as $line) {
            $lines[] = preg_replace_callback('/^[ \t]+/', static function (array $m): string {
                $col = 0;
                foreach (str_split($m[0]) as $c) {
                    $col += $c === "\t" ? 4 - ($col % 4) : 1;
                }
                return str_repeat(' ', $col);
            }, $line) ?? $line;
        }
        return $this->renderParts($this->blocks($lines), false);
    }

    /** Plain text of the rendered body, for the search index. */
    public function plainText(string $markdown): string
    {
        $html = $this->render($markdown);
        $html = preg_replace('#</(?:p|h[1-6]|li|blockquote|pre|ul|ol|tr)>|<br>|<hr>#', "\n", $html) ?? $html;
        $html = preg_replace('#</t[dh]>#', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/ ?\n ?/', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
        return trim($text);
    }

    // ---- blocks ----

    /**
     * @param list<string> $lines
     * @return list<array{string, string}> parts: ['p', inlineHtml] or ['b', blockHtml]
     */
    private function blocks(array $lines): array
    {
        $parts = [];
        $n = count($lines);
        $i = 0;
        while ($i < $n) {
            $line = $lines[$i];
            if (trim($line) === '') {
                $i++;
                continue;
            }
            if (preg_match('/^ {0,3}(`{3,}|~{3,})[ \t]*([^`]*)$/D', $line, $m) === 1) {
                $char = $m[1][0];
                $len = strlen($m[1]);
                $info = trim($m[2]);
                $code = [];
                $i++;
                $closer = '/^ {0,3}' . preg_quote($char, '/') . '{' . $len . ',}[ \t]*$/D';
                while ($i < $n && preg_match($closer, $lines[$i]) !== 1) {
                    $code[] = $lines[$i];
                    $i++;
                }
                $i++;
                $word = explode(' ', $info)[0];
                $cls = preg_match('/^[A-Za-z0-9_+-]{1,32}$/D', $word) === 1 ? ' class="language-' . $word . '"' : '';
                $parts[] = ['b', '<pre><code' . $cls . '>' . self::esc(implode("\n", $code)) . ($code === [] ? '' : "\n") . '</code></pre>'];
                continue;
            }
            if (preg_match('/^ {0,3}(#{1,6})(?:[ \t]+(.*?))?(?:[ \t]+#+)?[ \t]*$/D', $line, $m) === 1) {
                $lvl = strlen($m[1]);
                $parts[] = ['b', "<h$lvl>" . $this->inline($m[2] ?? '') . "</h$lvl>"];
                $i++;
                continue;
            }
            if ($this->isHr($line)) {
                $parts[] = ['b', '<hr>'];
                $i++;
                continue;
            }
            if (preg_match('/^ {0,3}>/', $line) === 1) {
                $inner = [];
                while ($i < $n) {
                    if (preg_match('/^ {0,3}> ?(.*)$/D', $lines[$i], $m) === 1) {
                        $inner[] = $m[1];
                    } elseif (trim($lines[$i]) !== '' && !$this->interrupts($lines[$i]) && $inner !== [] && trim(end($inner)) !== '') {
                        $inner[] = $lines[$i];
                    } else {
                        break;
                    }
                    $i++;
                }
                $parts[] = ['b', "<blockquote>\n" . $this->renderParts($this->blocks($inner), false) . '</blockquote>'];
                continue;
            }
            if ($this->listMarker($line) !== null) {
                $parts[] = ['b', $this->list($lines, $i)];
                continue;
            }
            if (preg_match('/^ {4}/', $line) === 1) {
                $code = [];
                while ($i < $n && (trim($lines[$i]) === '' || str_starts_with($lines[$i], '    '))) {
                    $code[] = trim($lines[$i]) === '' ? '' : substr($lines[$i], 4);
                    $i++;
                }
                while ($code !== [] && end($code) === '') {
                    array_pop($code);
                }
                $parts[] = ['b', '<pre><code>' . self::esc(implode("\n", $code)) . "\n</code></pre>"];
                continue;
            }
            $table = $this->tableHead($lines, $i);
            if ($table !== null) {
                $parts[] = ['b', $this->table($lines, $i, $table)];
                continue;
            }
            $para = [ltrim($line)];
            $i++;
            $heading = 0;
            while ($i < $n && trim($lines[$i]) !== '') {
                if (preg_match('/^ {0,3}=+[ \t]*$/D', $lines[$i]) === 1) {
                    $heading = 1;
                } elseif (preg_match('/^ {0,3}-+[ \t]*$/D', $lines[$i]) === 1) {
                    $heading = 2;
                }
                if ($heading > 0) {
                    $i++;
                    break;
                }
                if ($this->interrupts($lines[$i]) || $this->tableHead($lines, $i) !== null) {
                    break;
                }
                $para[] = ltrim($lines[$i]);
                $i++;
            }
            $text = rtrim(implode("\n", $para));
            $parts[] = $heading > 0
                ? ['b', "<h$heading>" . $this->inline($text) . "</h$heading>"]
                : ['p', $this->inline($text)];
        }
        return $parts;
    }

    private const TABLE_MAX_COLUMNS = 64;

    /**
     * Splits one table row into trimmed cell sources. A backslash-escaped pipe stays inside its cell;
     * other escapes are left for the inline pass. One linear scan, no backtracking.
     *
     * @return list<string>
     */
    private static function tableCells(string $line): array
    {
        $line = trim($line);
        $len = strlen($line);
        $cells = [];
        $cur = '';
        $endedWithPipe = false;
        for ($k = 0; $k < $len; $k++) {
            $c = $line[$k];
            $endedWithPipe = false;
            if ($c === '\\' && $k + 1 < $len) {
                $cur .= $line[$k + 1] === '|' ? '|' : $c . $line[$k + 1];
                $k++;
            } elseif ($c === '|') {
                $cells[] = trim($cur);
                $cur = '';
                $endedWithPipe = true;
            } else {
                $cur .= $c;
            }
        }
        if (!$endedWithPipe) {
            $cells[] = trim($cur);
        }
        if ($line !== '' && $line[0] === '|') {
            array_shift($cells);
        }
        return $cells;
    }

    /**
     * If line $i is a table header and line $i+1 is a matching delimiter row, the column alignments
     * ('' for none, else left, center or right).
     *
     * @param list<string> $lines
     * @return list<string>|null
     */
    private function tableHead(array $lines, int $i): ?array
    {
        if (!isset($lines[$i + 1]) || !str_contains($lines[$i], '|') || !str_contains($lines[$i + 1], '|')) {
            return null;
        }
        if (preg_match('/^ {0,3}\S/', $lines[$i]) !== 1 || preg_match('/^ {0,3}\S/', $lines[$i + 1]) !== 1) {
            return null;
        }
        $delim = self::tableCells($lines[$i + 1]);
        $count = count($delim);
        if ($count === 0 || $count > self::TABLE_MAX_COLUMNS || count(self::tableCells($lines[$i])) !== $count) {
            return null;
        }
        $aligns = [];
        foreach ($delim as $cell) {
            if (preg_match('/^(:)?-+(:)?$/D', $cell, $m) !== 1) {
                return null;
            }
            $left = ($m[1] ?? '') !== '';
            $right = ($m[2] ?? '') !== '';
            $aligns[] = $left && $right ? 'center' : ($left ? 'left' : ($right ? 'right' : ''));
        }
        return $aligns;
    }

    /**
     * @param list<string> $lines
     * @param list<string> $aligns
     */
    private function table(array $lines, int &$i, array $aligns): string
    {
        $n = count($lines);
        $count = count($aligns);
        $row = function (array $cells, string $tag) use ($aligns, $count): string {
            $html = '<tr>';
            for ($c = 0; $c < $count; $c++) {
                $cls = $aligns[$c] === '' ? '' : ' class="align-' . $aligns[$c] . '"';
                $html .= "<$tag$cls>" . $this->inline($cells[$c] ?? '') . "</$tag>";
            }
            return $html . "</tr>\n";
        };
        $html = "<div class=\"table-wrap\" role=\"region\" aria-label=\"Table\" tabindex=\"0\">\n<table>\n<thead>\n"
            . $row(self::tableCells($lines[$i]), 'th') . "</thead>\n";
        $i += 2;
        $body = '';
        while ($i < $n && trim($lines[$i]) !== '' && !$this->interrupts($lines[$i])) {
            $body .= $row(self::tableCells($lines[$i]), 'td');
            $i++;
        }
        if ($body !== '') {
            $html .= "<tbody>\n" . $body . "</tbody>\n";
        }
        return $html . "</table>\n</div>";
    }

    /**
     * @param list<array{string, string}> $parts
     */
    private function renderParts(array $parts, bool $tight): string
    {
        if ($tight) {
            $out = '';
            $lastBlock = false;
            foreach ($parts as [$kind, $html]) {
                $out .= ($out === '' ? '' : "\n") . $html;
                $lastBlock = $kind === 'b';
            }
            return $out . ($lastBlock ? "\n" : '');
        }
        $out = '';
        foreach ($parts as [$kind, $html]) {
            $out .= ($kind === 'p' ? "<p>$html</p>" : $html) . "\n";
        }
        return $out;
    }

    private function isHr(string $line): bool
    {
        return preg_match('/^ {0,3}([-*_])(?:[ \t]*\1){2,}[ \t]*$/D', $line) === 1;
    }

    private function interrupts(string $line): bool
    {
        return preg_match('/^ {0,3}(?:`{3,}|~{3,})/', $line) === 1
            || preg_match('/^ {0,3}#{1,6}(?:[ \t]|$)/', $line) === 1
            || $this->isHr($line)
            || preg_match('/^ {0,3}>/', $line) === 1
            || preg_match('/^ {0,3}(?:[-*+]|1[.)]) +\S/', $line) === 1;
    }

    /**
     * @return array{int, string, bool, int, string}|null [markerIndent, marker, ordered, contentIndent, firstContent]
     */
    private function listMarker(string $line): ?array
    {
        if ($this->isHr($line)) {
            return null;
        }
        if (preg_match('/^( {0,3})([-*+]|[0-9]{1,9}[.)])( *)(.*)$/D', $line, $m) !== 1) {
            return null;
        }
        $spaces = strlen($m[3]);
        $rest = $m[4];
        if ($spaces === 0 && $rest !== '') {
            return null;
        }
        if ($rest === '') {
            $spaces = 1;
        } elseif ($spaces > 4) {
            $rest = str_repeat(' ', $spaces - 1) . $rest;
            $spaces = 1;
        }
        $ordered = ctype_digit($m[2][0]);
        return [strlen($m[1]), $m[2], $ordered, strlen($m[1]) + strlen($m[2]) + $spaces, $rest];
    }

    /**
     * @param list<string> $lines
     */
    private function list(array $lines, int &$i): string
    {
        $n = count($lines);
        $first = $this->listMarker($lines[$i]);
        assert($first !== null);
        $ordered = $first[2];
        $kind = $ordered ? substr($first[1], -1) : $first[1];
        $start = $ordered ? (int) $first[1] : 1;
        $items = [];
        $loose = false;
        while ($i < $n) {
            $mk = $this->listMarker($lines[$i]);
            if ($mk === null || $mk[2] !== $ordered || ($ordered ? substr($mk[1], -1) : $mk[1]) !== $kind) {
                break;
            }
            $content = $mk[3];
            $item = [$mk[4]];
            $i++;
            $continueList = false;
            while ($i < $n) {
                $l = $lines[$i];
                if (trim($l) === '') {
                    $j = $i;
                    while ($j < $n && trim($lines[$j]) === '') {
                        $j++;
                    }
                    if ($j >= $n) {
                        $i = $j;
                        break;
                    }
                    $indent = strlen($lines[$j]) - strlen(ltrim($lines[$j], ' '));
                    if ($indent >= $content) {
                        if ($this->listMarker(substr($lines[$j], $content)) === null) {
                            $loose = true;
                        }
                        for (; $i < $j; $i++) {
                            $item[] = '';
                        }
                        continue;
                    }
                    $sib = $this->listMarker($lines[$j]);
                    if ($sib !== null && $sib[2] === $ordered && ($ordered ? substr($sib[1], -1) : $sib[1]) === $kind) {
                        $loose = true;
                        $continueList = true;
                    }
                    $i = $j;
                    break;
                }
                $indent = strlen($l) - strlen(ltrim($l, ' '));
                if ($indent >= $content) {
                    $item[] = substr($l, $content);
                } elseif (trim((string) end($item)) !== '' && !$this->interrupts($l) && $this->listMarker($l) === null) {
                    $item[] = ltrim($l);
                } else {
                    break;
                }
                $i++;
            }
            $items[] = $item;
            if (!$continueList && $i < $n) {
                $next = $this->listMarker($lines[$i]);
                if ($next === null || $next[2] !== $ordered || ($ordered ? substr($next[1], -1) : $next[1]) !== $kind) {
                    break;
                }
            }
        }
        $tag = $ordered ? 'ol' : 'ul';
        $attr = $ordered && $start !== 1 ? ' start="' . $start . '"' : '';
        $html = "<$tag$attr>\n";
        foreach ($items as $item) {
            $parts = $this->blocks($item);
            $html .= $loose
                ? "<li>\n" . $this->renderParts($parts, false) . "</li>\n"
                : '<li>' . $this->renderParts($parts, true) . "</li>\n";
        }
        return $html . "</$tag>";
    }

    // ---- inline ----

    private function inline(string $text): string
    {
        /** @var list<string> $ph */
        $ph = [];
        $hold = static function (string $html) use (&$ph): string {
            $ph[] = $html;
            return "\0" . (count($ph) - 1) . "\0";
        };

        $text = preg_replace_callback('/(`+)(.+?)(?<!`)\1(?!`)/s', function (array $m) use ($hold): string {
            $c = str_replace("\n", ' ', $m[2]);
            if (strlen($c) > 2 && $c[0] === ' ' && substr($c, -1) === ' ' && trim($c) !== '') {
                $c = substr($c, 1, -1);
            }
            return $hold('<code>' . self::esc($c) . '</code>');
        }, $text) ?? $text;

        $linkText = '((?:[^\[\]\\\\]|\\\\.|\[(?:[^\[\]\\\\]|\\\\.)*\])*)';
        $dest = '(<[^<>\n]*>|[^\s()<>]*(?:\([^\s()]*\)[^\s()]*)*)';
        $title = '(?:\s+(?:"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\'))?';
        $text = preg_replace_callback(
            '/(!?)\[' . $linkText . '\]\(\s*' . $dest . $title . '\s*\)/',
            function (array $m) use ($hold): string {
                $label = $m[2];
                $url = self::unescape(trim($m[3], '<>'));
                $t = ($m[4] ?? '') !== '' ? $m[4] : ($m[5] ?? '');
                $titleAttr = $t !== '' ? ' title="' . self::attr(self::unescape($t)) . '"' : '';
                if ($m[1] === '!') {
                    $alt = self::unescape($label);
                    $src = $this->imageSrc($url);
                    if ($src === null) {
                        return $hold(self::esc($alt));
                    }
                    return $hold('<img src="' . self::attr($src) . '" alt="' . self::attr($alt) . '"' . $titleAttr . '>');
                }
                $inner = $this->inline($label);
                $href = $this->linkHref($url);
                if ($href === null) {
                    return $hold($inner);
                }
                return $hold('<a href="' . self::attr($href) . '"' . $titleAttr . '>' . $inner . '</a>');
            },
            $text,
        ) ?? $text;

        $text = preg_replace_callback(
            '/<(https?:\/\/[^\s<>]+|mailto:[^\s<>]+|[^\s<>@:]+@[^\s<>@:]+\.[^\s<>@:]+)>/',
            function (array $m) use ($hold): string {
                $target = str_contains($m[1], ':') ? $m[1] : 'mailto:' . $m[1];
                $href = $this->linkHref($target);
                return $href === null ? $hold(self::esc($m[0])) : $hold('<a href="' . self::attr($href) . '">' . self::esc($m[1]) . '</a>');
            },
            $text,
        ) ?? $text;

        $text = preg_replace_callback('/\\\\([!-\/:-@\[-`{-~])/', static fn(array $m): string => $hold(self::esc($m[1])), $text) ?? $text;

        // Encode everything that is left; placeholders (NUL-delimited) survive.
        $text = self::esc($text);

        $text = preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/s', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/(?<![A-Za-z0-9_])__(?=\S)(.+?)(?<=\S)__(?![A-Za-z0-9_])/s', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/\*(?=[^\s*])(.+?)(?<=[^\s*])\*/s', '<em>$1</em>', $text) ?? $text;
        $text = preg_replace('/(?<![A-Za-z0-9_])_(?=[^\s_])(.+?)(?<=[^\s_])_(?![A-Za-z0-9_])/s', '<em>$1</em>', $text) ?? $text;

        $text = preg_replace('/(?: {2,}|\\\\)\n/', "<br>\n", $text) ?? $text;
        $text = preg_replace('/ +\n/', "\n", $text) ?? $text;

        for ($guard = 0; $guard < 8 && str_contains($text, "\0"); $guard++) {
            $text = preg_replace_callback('/\0(\d+)\0/', static fn(array $m): string => $ph[(int) $m[1]] ?? '', $text) ?? $text;
        }
        return $text;
    }

    private function linkHref(string $url): ?string
    {
        $url = preg_replace('/[\x00-\x1F\x7F]/', '', trim($url)) ?? '';
        $probe = preg_replace('/\s+/', '', $url) ?? '';
        if ($probe === '') {
            return null;
        }
        if (preg_match('/^([A-Za-z][A-Za-z0-9+.\-]*):/', $probe, $m) === 1) {
            return in_array(strtolower($m[1]), ['http', 'https', 'mailto'], true) ? $probe : null;
        }
        // No scheme: relative reference. A colon before the first / ? # would
        // be parsed as a scheme by some agents, so refuse it.
        $pos = strcspn($probe, '/?#');
        if (str_contains(substr($probe, 0, $pos), ':')) {
            return null;
        }
        return $url;
    }

    private function imageSrc(string $url): ?string
    {
        $url = preg_replace('/[\x00-\x1F\x7F]/', '', trim($url)) ?? '';
        if (preg_match('#^data:image/(?:png|jpeg|gif|webp);base64,[A-Za-z0-9+/]+={0,2}$#D', $url) === 1) {
            return $url;
        }
        $path = null;
        $prefix = '';
        if (str_starts_with($url, $this->mediaPrefix)) {
            $path = substr($url, strlen($this->mediaPrefix));
            $prefix = $this->mediaPrefix;
        } elseif (str_starts_with($url, ltrim($this->mediaPrefix, '/'))) {
            $path = substr($url, strlen($this->mediaPrefix) - 1);
            $prefix = $this->mediaPrefix;
        } elseif ($this->siteOrigin !== '' && str_starts_with($url, rtrim($this->siteOrigin, '/') . $this->mediaPrefix)) {
            $prefix = rtrim($this->siteOrigin, '/') . $this->mediaPrefix;
            $path = substr($url, strlen($prefix));
        }
        if ($path === null || $path === '' || preg_match('#^[A-Za-z0-9._~/%+@-]+$#D', $path) !== 1) {
            return null;
        }
        if (preg_match('#(^|/)\.{1,2}(/|$)#', $path) === 1 || str_contains($path, '//') || preg_match('/%(?:2e|2f|5c)/i', $path) === 1) {
            return null;
        }
        return $prefix . $path;
    }

    private static function unescape(string $s): string
    {
        return preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $s) ?? $s;
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function attr(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
    }
}
