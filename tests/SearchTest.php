<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Search;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class SearchTest extends TestCase
{
    private Fixture $fx;
    private TestClient $http;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
        $this->http = new TestClient($this->fx->app());
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    public function testASearchFindsContentByBodyTermAcrossTypes(): void
    {
        $body = $this->http->get('/search', ['q' => 'zebra'])->body;
        foreach (['/blog/alpha', '/about', '/docs/guide/config'] as $href) {
            self::assertStringContainsString('href="' . $href . '"', $body);
        }
        self::assertStringNotContainsString('/blog/beta', $body);
    }

    public function testTheDocsSearchOnlyReturnsDocs(): void
    {
        $body = $this->http->get('/docs/search', ['q' => 'zebra'])->body;
        self::assertStringContainsString('/docs/guide/config', $body);
        self::assertStringNotContainsString('/blog/alpha', $body);
        self::assertStringNotContainsString('href="/about"', $body);
    }

    public function testTheMatchedWordIsHighlightedInTheSnippet(): void
    {
        $body = $this->http->get('/search', ['q' => 'zebra'])->body;
        self::assertStringContainsString('<mark>zebra</mark>', $body);
    }

    public function testATitleMatchOutranksABodyMatch(): void
    {
        $this->fx->write('posts/2026-10-31-body-only.md', $this->fx->post('Aardvark Notes', '2026-10-31T09:00:00Z', '', "Mentions a quokka once in passing.\n"));
        $this->fx->write('posts/2026-10-26-title-hit.md', $this->fx->post('Quokka Field Guide', '2026-10-26T09:00:00Z', '', "Nothing relevant to the animal here.\n"));
        $this->fx->reindex();
        $body = $this->http->get('/search', ['q' => 'quokka'])->body;
        $title = strpos($body, '/blog/quokka-field-guide');
        $text = strpos($body, '/blog/aardvark-notes');
        self::assertNotFalse($title);
        self::assertNotFalse($text);
        self::assertLessThan($text, $title, 'the page with the word in its title comes first');
    }

    public function testScriptInABodyIsEscapedInTheSnippet(): void
    {
        $body = $this->http->get('/search', ['q' => 'markup'])->body;
        self::assertStringContainsString('href="/blog/gamma"', $body);
        self::assertStringContainsString('&lt;script&gt;', $body);
        self::assertStringNotContainsString('<script>alert', $body);
        self::assertSame(1, substr_count($body, '<script'), 'only the page JSON-LD, never the post body');
    }

    public function testMarkupTypedIntoTheSearchBoxIsEscapedEverywhere(): void
    {
        $q = '"><img src=x onerror=alert(1)>';
        $body = $this->http->get('/search', ['q' => $q])->body;
        self::assertStringNotContainsString('<img src=x', $body);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $body);
    }

    public function testASnippetCannotSmuggleItsOwnMarkTags(): void
    {
        self::assertSame('a <mark>b</mark> &lt;mark&gt;c', Search::mark("a \u{E000}b\u{E001} <mark>c"));
        self::assertSame('x &lt;b&gt; y', Search::mark("x <b> \u{E000}y"), 'an unpaired delimiter is dropped');
    }

    public function testDraftsScheduledAndHiddenContentNeverAppear(): void
    {
        $body = $this->http->get('/search', ['q' => 'Never public Hidden Not yet'])->body;
        self::assertStringNotContainsString('secret-draft', $body);
        self::assertStringNotContainsString('coming-later', $body);
        self::assertStringNotContainsString('/hidden', $body);
        self::assertStringContainsString('No results', $this->http->get('/search', ['q' => 'Never'])->body);
    }

    public function testSyntaxCharactersCannotBreakTheQuery(): void
    {
        foreach (['"', 'zebra AND', 'zebra*', 'title:zebra', '(', 'NEAR(a b)', '-zebra', "zebra'; DROP TABLE content_index;--"] as $q) {
            self::assertSame(200, $this->http->get('/search', ['q' => $q])->status, $q);
        }
        self::assertSame(200, $this->http->get('/search', ['q' => ''])->status);
        self::assertSame(200, $this->http->get('/docs/search')->status);
    }

    public function testEmptyAndNoResultSearchesSaySo(): void
    {
        self::assertStringContainsString('No results for qzxv', $this->http->get('/search', ['q' => 'qzxv'])->body);
    }

    public function testSearchPagesAreNotIndexable(): void
    {
        self::assertStringContainsString('noindex', $this->http->get('/search', ['q' => 'zebra'])->body);
    }

    public function testSearchResultPagesAreNeverStoredInThePageCache(): void
    {
        foreach (['/search', '/docs/search'] as $path) {
            foreach (['zebra', 'zebra', 'unique-' . $path] as $q) {
                $r = $this->http->get($path, ['q' => $q]);
                self::assertSame(200, $r->status);
                self::assertSame('MISS', $r->headers['X-Kip-Cache'], "$path?q=$q must not be served from the cache");
                self::assertStringContainsString('noindex', (string) $r->headers['X-Robots-Tag']);
            }
        }
        $cache = new \PDO('sqlite:' . $this->fx->data . '/cache.sqlite');
        self::assertSame(0, (int) $cache->query('SELECT COUNT(*) FROM pages')->fetchColumn(), 'junk queries must not consume cache rows');
        // A normal page still caches.
        $this->http->get('/blog/alpha');
        self::assertSame('HIT', $this->http->get('/blog/alpha')->headers['X-Kip-Cache']);
    }
}
