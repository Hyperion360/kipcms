<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Markdown;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Cms\Exporter;
use Kip\Cms\Export\LocalDestination;
use Kip\Cms\Redirects;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class MarkdownTableTest extends TestCase
{
    private function md(string $s): string
    {
        return (new Markdown())->render($s);
    }

    private function wrap(string $inner): string
    {
        return '<div class="table-wrap" role="region" aria-label="Table" tabindex="0">' . "\n<table>\n" . $inner . "</table>\n</div>\n";
    }

    public function testBasicTableWithHeaderAndBody(): void
    {
        $html = $this->md("| Name | Role |\n| --- | --- |\n| Ada | Author |\n| Bo | Editor |\n");
        self::assertSame($this->wrap(
            "<thead>\n<tr><th>Name</th><th>Role</th></tr>\n</thead>\n<tbody>\n<tr><td>Ada</td><td>Author</td></tr>\n<tr><td>Bo</td><td>Editor</td></tr>\n</tbody>\n",
        ), $html);
    }

    public function testPipesAtTheEdgesAreOptional(): void
    {
        self::assertSame(
            $this->md("| a | b |\n|---|---|\n| 1 | 2 |\n"),
            $this->md("a | b\n---|---\n1 | 2\n"),
        );
    }

    public function testAlignmentUsesClassNamesNeverInlineStyle(): void
    {
        $html = $this->md("| L | C | R | N |\n|:--|:-:|--:|---|\n| 1 | 2 | 3 | 4 |\n");
        self::assertStringContainsString('<th class="align-left">L</th><th class="align-center">C</th><th class="align-right">R</th><th>N</th>', $html);
        self::assertStringContainsString('<td class="align-left">1</td><td class="align-center">2</td><td class="align-right">3</td><td>4</td>', $html);
        self::assertStringNotContainsString('style=', $html);
        self::assertStringNotContainsString('align="', $html);
    }

    public function testInlineMarkdownWorksInsideCells(): void
    {
        $html = $this->md("| A | B |\n|---|---|\n| **bold** and *em* | [link](/x) `a|b` |\n");
        self::assertStringContainsString('<td><strong>bold</strong> and <em>em</em></td>', $html);
        self::assertStringContainsString('<a href="/x">link</a>', $html);
        self::assertStringNotContainsString('<code>', $html, 'an unescaped pipe splits the cell, even inside backticks');
    }

    public function testEscapedPipeStaysInTheCell(): void
    {
        $html = $this->md("| A | B |\n|---|---|\n| `a\\|b` | x\\|y |\n");
        self::assertStringContainsString('<td><code>a|b</code></td><td>x|y</td>', $html);
    }

    public function testCellsAreEscapedAndRawHtmlNeverRuns(): void
    {
        $html = $this->md("| <script>alert(1)</script> | <b onclick=x>y</b> |\n|---|---|\n| <img src=x onerror=alert(1)> | [x](javascript:alert(1)) |\n");
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<b ', $html);
        self::assertStringNotContainsString('href="javascript', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testAlignmentRowCannotCarryAnInjection(): void
    {
        $html = $this->md("| a | b |\n|:--\" onload=\"x|---|\n| 1 | 2 |\n");
        self::assertStringNotContainsString('<table', $html, 'a malformed delimiter row is not a table');
    }

    public function testShortRowsArePaddedAndLongRowsAreCut(): void
    {
        $html = $this->md("| a | b |\n|---|---|\n| 1 |\n| 1 | 2 | 3 |\n");
        self::assertStringContainsString('<tr><td>1</td><td></td></tr>', $html);
        self::assertStringContainsString('<tr><td>1</td><td>2</td></tr>', $html);
        self::assertStringNotContainsString('3', strip_tags($html));
    }

    public function testHeaderAndDelimiterColumnCountMustMatch(): void
    {
        self::assertSame("<p>| a | b |\n|---|</p>\n", $this->md("| a | b |\n|---|\n"));
        self::assertSame("<p>| a |\n|---|---|</p>\n", $this->md("| a |\n|---|---|\n"));
    }

    public function testHeaderOnlyTableHasNoBody(): void
    {
        $html = $this->md("| a | b |\n|---|---|\n");
        self::assertStringContainsString('<thead>', $html);
        self::assertStringNotContainsString('<tbody>', $html);
    }

    public function testTableEndsAtBlankLineAndAtOtherBlocks(): void
    {
        $html = $this->md("| a |\n|---|\n| 1 |\n\nafter\n");
        self::assertStringEndsWith("</table>\n</div>\n<p>after</p>\n", $html);
        $html = $this->md("| a |\n|---|\n| 1 |\n# Heading\n");
        self::assertStringEndsWith("</div>\n<h1>Heading</h1>\n", $html);
    }

    public function testTableCanFollowAParagraphLine(): void
    {
        $html = $this->md("Intro text\n| a | b |\n|---|---|\n| 1 | 2 |\n");
        self::assertStringStartsWith("<p>Intro text</p>\n", $html);
        self::assertStringContainsString('<th>a</th>', $html);
    }

    public function testTablesWorkInsideListsAndQuotes(): void
    {
        self::assertStringContainsString('<table>', $this->md("> | a |\n> |---|\n> | 1 |\n"));
        self::assertStringContainsString('<table>', $this->md("- item\n\n  | a |\n  |---|\n  | 1 |\n"));
    }

    public function testPlainLinesWithOnePipeAreNotATable(): void
    {
        self::assertSame("<p>a | b</p>\n", $this->md("a | b\n"));
        self::assertSame("<h2>a | b</h2>\n", $this->md("a | b\n---\n"));
    }

    public function testSearchTextKeepsCellsApart(): void
    {
        $text = (new Markdown())->plainText("| One | Two |\n|---|---|\n| red | blue |\n");
        self::assertStringContainsString('One Two', $text);
        self::assertStringContainsString('red blue', $text);
        self::assertStringNotContainsString('OneTwo', $text);
    }

    public function testPathologicalInputRendersQuickly(): void
    {
        $cases = [
            'pipes' => str_repeat('|', 60000),
            'dash pipes' => "|a|\n" . str_repeat('|-', 30000) . "\n",
            'backslashes' => "|a|b|\n|-|-|\n" . str_repeat('\\', 60000) . "\n",
            'colons' => "|a|\n|" . str_repeat(':', 60000) . "|\n",
            'wide' => '|' . str_repeat('a|', 20000) . "\n|" . str_repeat('-|', 20000) . "\n",
            'many rows' => "|a|b|\n|-|-|\n" . str_repeat("|*|_|\n", 8000),
            'emphasis cells' => "|a|\n|-|\n|" . str_repeat('*a ', 4000) . "|\n",
            'spaces' => "|a|\n|-|\n|" . str_repeat(' ', 60000) . "x|\n",
        ];
        foreach ($cases as $name => $input) {
            $t = hrtime(true);
            $this->md($input);
            $ms = (hrtime(true) - $t) / 1e6;
            self::assertLessThan(2000, $ms, "$name took {$ms}ms");
        }
    }

    public function testTheThemeStylesTheTableClassesAndDesignDocListsThem(): void
    {
        $css = \Kip\Cms\Site\Stylesheet::css();
        $doc = (string) file_get_contents(dirname(__DIR__) . '/docs/design.md');
        foreach (['table-wrap', 'align-left', 'align-center', 'align-right'] as $class) {
            self::assertStringContainsString('.' . $class, $css);
            self::assertStringContainsString('`.' . $class . '`', $doc);
        }
        self::assertStringNotContainsString('@import', $css);
    }

    public function testStaticExportIsByteIdenticalToTheDynamicPage(): void
    {
        $fx = new Fixture();
        try {
            $fx->write('authors/danilo.md', "---\nname: Danilo\n---\nAbout.\n");
            $fx->write('posts/2026-10-27-grid.md', $fx->post('Grid', '2026-10-27T09:00:00Z', '', "| Name | Qty |\n|:--|--:|\n| **Ada** | 3 |\n"));
            $fx->reindex();
            $app = $fx->app(false);
            $exporter = new Exporter($fx->pdo(), new Redirects($fx->pdo()), Exporter::kernelRenderer($app), '', '');
            $out = $fx->root . '/dist';
            $exporter->build(new LocalDestination($out));
            $dynamic = (new TestClient($fx->app()))->get('/blog/grid');
            self::assertStringContainsString('<th class="align-left">Name</th>', $dynamic->body);
            self::assertSame($dynamic->body, (string) file_get_contents($out . '/blog/grid/index.html'));
        } finally {
            $fx->cleanup();
        }
    }
}
