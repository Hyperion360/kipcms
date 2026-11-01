<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Frontmatter;
use Kip\Cms\FrontmatterException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FrontmatterTest extends TestCase
{
    public function testParsesScalars(): void
    {
        $m = Frontmatter::parse(<<<'Y'
title: "Announcing KipCMS"
slug: announcing-kipcms
status: draft
published_at: 2026-10-27T09:00:00-05:00
noindex: false
count: 42
ratio: 1.5
empty:
nothing: null
single: 'it''s'
# a comment
plain: hello world # trailing comment
Y);
        $this->assertSame('Announcing KipCMS', $m['title']);
        $this->assertSame('announcing-kipcms', $m['slug']);
        $this->assertSame('2026-10-27T09:00:00-05:00', $m['published_at']);
        $this->assertFalse($m['noindex']);
        $this->assertSame(42, $m['count']);
        $this->assertSame(1.5, $m['ratio']);
        $this->assertNull($m['empty']);
        $this->assertNull($m['nothing']);
        $this->assertSame("it's", $m['single']);
        $this->assertSame('hello world', $m['plain']);
    }

    public function testParsesInlineAndBlockLists(): void
    {
        $m = Frontmatter::parse("tags: [cms, seo]\nnone: []\nquoted: [\"a, b\", c]\naliases:\n  - /blog/2025/kipcms/\n  - /old/\nflush:\n- x\n- y\n");
        $this->assertSame(['cms', 'seo'], $m['tags']);
        $this->assertSame([], $m['none']);
        $this->assertSame(['a, b', 'c'], $m['quoted']);
        $this->assertSame(['/blog/2025/kipcms/', '/old/'], $m['aliases']);
        $this->assertSame(['x', 'y'], $m['flush']);
    }

    public function testParsesNestedDocsMapAndAnyKeyOneLevel(): void
    {
        $m = Frontmatter::parse("docs:\n  section: guide\n  order: 1\nextra:\n  a: x\n  list: [1, 2]\n");
        $this->assertSame(['section' => 'guide', 'order' => 1], $m['docs']);
        $this->assertSame(['a' => 'x', 'list' => [1, 2]], $m['extra']);
    }

    public function testParsesListOfFlatMaps(): void
    {
        $m = Frontmatter::parse("sources:\n  - url: https://example.com/a\n    title: \"A: b\"\n  - url: https://example.com/b\n");
        $this->assertSame([
            ['url' => 'https://example.com/a', 'title' => 'A: b'],
            ['url' => 'https://example.com/b'],
        ], $m['sources']);
    }

    public function testEmptyInputIsEmptyArray(): void
    {
        $this->assertSame([], Frontmatter::parse(''));
        $this->assertSame([], Frontmatter::parse("# only a comment\n\n"));
    }

    /** @return array<string, array{string}> */
    public static function corpus(): array
    {
        return [
            'basic post' => ["title: \"Announcing KipCMS\"\nslug: announcing-kipcms\ntype: post\nstatus: published\npublished_at: 2026-10-27T09:00:00-05:00\nauthor: danilo\nsummary: \"One line.\"\ntags: [cms, seo]\nnoindex: false\n"],
            'docs' => ["type: docs\ndocs:\n  section: guide\n  order: 1\n"],
            'aliases and canonical' => ["canonical: \"https://example.com/a\"\naliases:\n  - /blog/2025/kipcms/\n  - /x/\n"],
            'tricky strings' => ["a: \"true\"\nb: \"123\"\nc: \"null\"\nd: \"\"\ne: \"with: colon\"\nf: \"# hash\"\ng: \"line\\nbreak\"\nh: 'q''uote'\ni: \"  padded  \"\nj: \"[x]\"\nk: \"é ü 日本\"\n"],
            'numbers' => ["i: 7\nneg: -3\nf: 2.5\nz: 0\nlead: \"007\"\n"],
            'writing toolkit sources' => ["sources:\n  - url: https://example.com/study\n    title: \"A Study: Results\"\n    accessed: 2026-10-01\n  - url: https://example.com/other\n    title: Other\n"],
            'writing toolkit fact_check' => ["fact_check:\n  status: verified\n  checked_at: 2026-10-26T10:00:00Z\n  reviewer: agent-2\n  claims: [\"a, b\", c]\n"],
            'writing toolkit citations' => ["citations:\n  - key: smith2024\n    quote: \"It works.\"\n    page: 12\n  - key: lee2023\n    quote: \"Mostly.\"\n"],
            'unknown scalars and lists' => ["x_custom: hello\nx_list: [1, 2, 3]\nx_map:\n  k: v\nx_null: null\nx_bool: true\n"],
            'string list needing quotes' => ["tags: [\"a,b\", \"c d\", e-f]\n"],
            'plain list of strings' => ["mixed:\n  - one\n  - 2\n  - true\n"],
        ];
    }

    #[DataProvider('corpus')]
    public function testRoundTripPreservesValues(string $yaml): void
    {
        $first = Frontmatter::parse($yaml);
        $again = Frontmatter::parse(Frontmatter::serialize($first));
        $this->assertSame($first, $again);
        // and serialization is stable once normalized
        $this->assertSame(Frontmatter::serialize($first), Frontmatter::serialize($again));
    }

    public function testRoundTripKeepsUnknownKeyOrderAndValues(): void
    {
        $first = Frontmatter::parse("zeta: 1\nalpha:\n  b: 2\n  a: 1\nmid: [x]\n");
        $out = Frontmatter::parse(Frontmatter::serialize($first));
        $this->assertSame(['zeta', 'alpha', 'mid'], array_keys($out));
        $this->assertSame(['b' => 2, 'a' => 1], $out['alpha']);
    }

    /** @return array<string, array{string, int, string}> */
    public static function malformed(): array
    {
        return [
            'tab indent' => ["a:\n\tb: 1\n", 2, 'tab'],
            'no colon' => ["title Hello\n", 1, "key: value"],
            'duplicate key' => ["a: 1\nb: 2\na: 3\n", 3, 'duplicate'],
            'block scalar' => ["summary: |\n  text\n", 1, 'block scalar'],
            'folded scalar' => ["summary: >\n  text\n", 1, 'block scalar'],
            'flow map' => ["a: {b: 1}\n", 1, 'flow'],
            'anchor' => ["a: &x 1\n", 1, 'anchor'],
            'too deep' => ["a:\n  b:\n    c: 1\n", 2, 'one nesting level'],
            'too deep list under map' => ["a:\n  b:\n    - x\n", 2, 'one nesting level'],
            'unclosed quote' => ["a: \"oops\n", 1, 'quote'],
            'unclosed list' => ["a: [x, y\n", 1, 'list'],
            'nested inline list' => ["a: [[1], 2]\n", 1, 'nested'],
            'colon in plain' => ["title: Foo: bar\n", 1, 'quote'],
            'bad indent' => ["  a: 1\n", 1, 'indent'],
            'mixed list and map' => ["a:\n  - x\n  k: v\n", 3, 'list'],
            'bad escape' => ["a: \"\\q\"\n", 1, 'escape'],
        ];
    }

    #[DataProvider('malformed')]
    public function testMalformedInputThrowsWithFileAndLine(string $yaml, int $line, string $needle): void
    {
        try {
            Frontmatter::parse($yaml, 'posts/x.md');
            $this->fail('expected FrontmatterException');
        } catch (FrontmatterException $e) {
            $this->assertSame('posts/x.md', $e->sourceFile);
            $this->assertSame($line, $e->lineNo);
            $this->assertStringContainsString("posts/x.md:$line", $e->getMessage());
            $this->assertStringContainsStringIgnoringCase($needle, $e->getMessage());
        }
    }

    public function testFirstLineOffsetShiftsReportedLines(): void
    {
        try {
            Frontmatter::parse("a: 1\nbroken line\n", 'f.md', 2);
            $this->fail('expected exception');
        } catch (FrontmatterException $e) {
            $this->assertSame(3, $e->lineNo);
        }
    }

    public function testSerializeRejectsStructuresDeeperThanGrammar(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Frontmatter::serialize(['a' => ['b' => ['c' => 1]]]);
    }

    public function testSerializeQuotesStringsThatWouldParseAsOtherTypes(): void
    {
        $out = Frontmatter::serialize(['a' => 'true', 'b' => '12', 'c' => '', 'd' => 'plain text']);
        $this->assertStringContainsString("a: \"true\"\n", $out);
        $this->assertStringContainsString("b: \"12\"\n", $out);
        $this->assertStringContainsString("c: \"\"\n", $out);
        $this->assertStringContainsString("d: plain text\n", $out);
    }
}
