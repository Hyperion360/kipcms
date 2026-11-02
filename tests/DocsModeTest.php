<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\DocsNav;
use Kip\Cms\DocsToc;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class DocsModeTest extends TestCase
{
    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function doc(string $rel, string $title, string $docs, string $body = "Text.\n"): void
    {
        $this->fx->write($rel, "---\ntitle: $title\ntype: docs\nstatus: published\nsummary: S\ndocs:\n$docs---\n$body");
    }

    private function get(string $path): string
    {
        $this->fx->reindex();
        $r = (new TestClient($this->fx->app()))->get($path);
        self::assertSame(200, $r->status, $path);
        return $r->body;
    }

    /** Just the docs sidebar, so the site header's own aria-current does not count. */
    private static function sidebar(string $body): string
    {
        self::assertSame(1, preg_match('~<nav class="docs-nav" aria-label="Docs">.*?</nav>~s', $body, $m));
        return $m[0];
    }

    /** @return list<array<string, mixed>> */
    private static function rows(): array
    {
        return [
            ['slug' => 'z', 'title' => 'Z', 'section' => 'late', 'order' => 1],
            ['slug' => 'b', 'title' => 'B', 'section' => 'early', 'order' => 5],
            ['slug' => 'a', 'title' => 'A', 'section' => 'early', 'order' => 5],
            ['slug' => 'k', 'title' => 'K', 'section' => 'early', 'order' => 0],
            ['slug' => 'u2', 'title' => 'U2', 'section' => 'loose', 'order' => null],
            ['slug' => 'u1', 'title' => 'U1', 'section' => 'loose', 'order' => null],
            ['slug' => 'm', 'title' => 'M', 'section' => 'mid', 'order' => 3],
        ];
    }

    // Ordering

    public function testSectionTakesItsSmallestChildOrderAndUnorderedSink(): void
    {
        $s = DocsNav::sections(self::rows());
        self::assertSame(['early', 'late', 'mid', 'loose'], array_column($s, 'section'));
        self::assertSame(['k', 'a', 'b'], array_column($s[0]['pages'], 'slug'), 'order 0 first, equal orders break by slug');
        self::assertSame(['u1', 'u2'], array_column($s[3]['pages'], 'slug'));
    }

    public function testPrevAndNextCrossSectionBoundaries(): void
    {
        $n = DocsNav::neighbors(self::rows(), 'early', 'b');
        self::assertSame('/docs/late/z', $n['next']['href']);
        self::assertSame('Z', $n['next']['label']);
        self::assertSame('/docs/early/a', $n['prev']['href']);
        self::assertNull(DocsNav::neighbors(self::rows(), 'early', 'k')['prev']);
        self::assertNull(DocsNav::neighbors(self::rows(), 'loose', 'u2')['next']);
        self::assertSame(['prev' => null, 'next' => null], DocsNav::neighbors(self::rows(), 'x', 'nope'));
    }

    // Prev/next override chain

    public function testPrevAndNextFalseRemoveTheLink(): void
    {
        $n = DocsNav::neighbors(self::rows(), 'early', 'a', ['prev' => false, 'next' => false]);
        self::assertSame(['prev' => null, 'next' => null], $n);
    }

    public function testAStringRelabelsButKeepsTheTarget(): void
    {
        $n = DocsNav::neighbors(self::rows(), 'early', 'a', ['next' => 'Keep going', 'prev' => 'Back up']);
        self::assertSame(['href' => '/docs/early/b', 'label' => 'Keep going'], array_intersect_key($n['next'], ['href' => 1, 'label' => 1]));
        self::assertSame('Back up', $n['prev']['label']);
    }

    public function testALinkAndLabelFabricateALinkEvenAtTheEnds(): void
    {
        $n = DocsNav::neighbors(self::rows(), 'loose', 'u2', ['next_link' => '/changelog', 'next_label' => 'Changelog']);
        self::assertSame(['href' => '/changelog', 'label' => 'Changelog'], array_intersect_key((array) $n['next'], ['href' => 1, 'label' => 1]));
        $n = DocsNav::neighbors(self::rows(), 'early', 'a', ['next_link' => 'https://example.com/x']);
        self::assertSame('https://example.com/x', $n['next']['label'], 'no label falls back to the link');
    }

    public function testUnsafeFabricatedLinksAreIgnored(): void
    {
        foreach (['javascript:alert(1)', '//evil.test', 'data:text/html,x', ''] as $bad) {
            $n = DocsNav::neighbors(self::rows(), 'early', 'a', ['next_link' => $bad, 'next_label' => 'X']);
            self::assertSame('/docs/early/b', $n['next']['href'], $bad);
        }
    }

    public function testOverridesWorkOnARenderedPage(): void
    {
        $this->doc('docs/guide/01-install.md', 'Install', "  section: guide\n  order: 1\n  prev: false\n  next: Onward to config\n");
        $this->doc('docs/guide/02-config.md', 'Configure', "  section: guide\n  order: 2\n  next_link: /changelog\n  next_label: What's new\n");
        $body = $this->get('/docs/guide/install');
        self::assertStringNotContainsString('rel="prev"', $body);
        self::assertStringContainsString('rel="next" href="/docs/guide/configure">Next: Onward to config', $body);
        $body = $this->get('/docs/guide/configure');
        self::assertStringContainsString('rel="next" href="/changelog">Next: What&#039;s new', $body);
    }

    // Sidebar

    public function testOnlyTheCurrentSectionStartsOpenAndTheCurrentPageIsMarked(): void
    {
        $body = self::sidebar($this->get('/docs/reference/cli'));
        self::assertSame(1, substr_count($body, '<details open'));
        self::assertMatchesRegularExpression('~<details open>\s*<summary>Reference</summary>~', $body);
        self::assertMatchesRegularExpression('~<details>\s*<summary>Guide</summary>~', $body);
        self::assertSame(1, substr_count($body, 'aria-current="page"'));
        self::assertStringContainsString('<a href="/docs/reference/cli" aria-current="page">CLI</a>', $body);
    }

    public function testTheDocsIndexOpensEverySection(): void
    {
        $body = self::sidebar($this->get('/docs'));
        self::assertSame(2, substr_count($body, '<details open'));
        self::assertStringNotContainsString('aria-current', $body);
    }

    public function testTheSidebarNeedsNoScript(): void
    {
        $body = $this->get('/docs/guide/install');
        self::assertSame(1, substr_count($body, '<script'), 'only the JSON-LD block');
    }

    // Table of contents

    public function testHeadingsGetStableIdsAndTheTocListsH2AndH3(): void
    {
        $r = DocsToc::build("<h1>Title</h1>\n<h2>Install it</h2>\n<h3>With <code>composer</code></h3>\n<h4>Deep</h4>\n<h2>Install it</h2>\n", null);
        self::assertStringContainsString('<h2 id="install-it">Install it</h2>', $r['html']);
        self::assertStringContainsString('<h3 id="with-composer">With <code>composer</code></h3>', $r['html']);
        self::assertStringContainsString('<h2 id="install-it-2">Install it</h2>', $r['html'], 'a repeated heading gets a numbered id');
        self::assertStringContainsString('<h4 id="deep">Deep</h4>', $r['html'], 'every heading is linkable');
        self::assertStringContainsString('<h1>Title</h1>', $r['html'], 'the page title is left alone');
        self::assertSame([[2, 'install-it', 'Install it'], [3, 'with-composer', 'With composer'], [2, 'install-it-2', 'Install it']], array_map(static fn(array $t): array => [$t['level'], $t['id'], $t['text']], $r['toc']));
    }

    public function testTocDepthIsOverridable(): void
    {
        $html = "<h2>A</h2><h3>B</h3><h4>C</h4>";
        self::assertCount(1, DocsToc::build($html, 'h2')['toc']);
        self::assertCount(3, DocsToc::build($html, 'h2-h4')['toc']);
        self::assertSame([], DocsToc::build($html, false)['toc']);
        self::assertStringContainsString('id="a"', DocsToc::build($html, false)['html'], 'ids stay even when the list is off');
        self::assertCount(2, DocsToc::build($html, 'nonsense')['toc'], 'a bad value falls back to the default');
    }

    public function testHeadingTextIsEscapedAndIdsAreSafe(): void
    {
        $r = DocsToc::build('<h2>Fish &amp; &lt;chips&gt; "quoted"</h2><h2>&#33;&#33;</h2>', null);
        self::assertStringContainsString('id="fish-chips-quoted"', $r['html']);
        self::assertSame('Fish & <chips> "quoted"', $r['toc'][0]['text'], 'toc text is decoded once, the view escapes it');
        self::assertSame('section', $r['toc'][1]['id'], 'a heading with no letters still gets an id');
    }

    public function testARenderedDocsPageShowsAnEscapedTocLinkedToHeadingIds(): void
    {
        $this->doc('docs/guide/01-install.md', 'Install', "  section: guide\n  order: 1\n", "## Fish & <chips>\n\ntext\n\n### Sub part\n\n#### Too deep\n");
        $body = $this->get('/docs/guide/install');
        self::assertStringContainsString('<nav class="toc" aria-label="On this page">', $body);
        self::assertStringContainsString('<a href="#fish-chips">Fish &amp; &lt;chips&gt;</a>', $body);
        self::assertStringContainsString('<a href="#sub-part">Sub part</a>', $body);
        self::assertStringNotContainsString('<a href="#too-deep">', $body);
        self::assertStringContainsString('<h2 id="fish-chips">', $body);
    }

    public function testTocFalseHidesTheListButNotTheAnchors(): void
    {
        $this->doc('docs/guide/01-install.md', 'Install', "  section: guide\n  order: 1\n  toc: false\n", "## One\n\n## Two\n");
        $body = $this->get('/docs/guide/install');
        self::assertStringNotContainsString('On this page', $body);
        self::assertStringContainsString('<h2 id="one">', $body);
    }

    public function testAPageWithFewerThanTwoHeadingsHasNoToc(): void
    {
        $this->doc('docs/guide/01-install.md', 'Install', "  section: guide\n  order: 1\n", "## Only one\n");
        self::assertStringNotContainsString('On this page', $this->get('/docs/guide/install'));
    }
}
