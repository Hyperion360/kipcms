<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class PublicRenderTest extends TestCase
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

    public function testHomeListsPublishedPostsNewestFirstInArticles(): void
    {
        $r = $this->http->get('/');
        self::assertSame(200, $r->status);
        self::assertSame(3, substr_count($r->body, '<article class="post-item">'));
        self::assertLessThan(strpos($r->body, 'Alpha'), strpos($r->body, 'Gamma'));
        self::assertStringNotContainsString('Secret Draft', $r->body);
        self::assertStringNotContainsString('Coming Later', $r->body);
        self::assertStringContainsString('<title>Demo Site</title>', $r->body);
    }

    public function testLayoutHasLandmarksAndMarksTheCurrentNavItem(): void
    {
        $body = $this->http->get('/blog')->body;
        foreach (['<header class="site-head">', '<main', '<footer class="site-foot">', '<nav class="site-nav" aria-label="Primary">', 'lang="en"'] as $needle) {
            self::assertStringContainsString($needle, $body);
        }
        self::assertMatchesRegularExpression('#<a href="/blog" aria-current="page">Blog</a>#', $body);
        self::assertDoesNotMatchRegularExpression('#<a href="/" aria-current#', $body);
        self::assertSame(1, substr_count($body, '<script'), 'the only script is the JSON-LD block');
        self::assertStringContainsString('<script type="application/ld+json">', $body);
    }

    public function testPostRendersAsArticleWithRelatedAsideAndTags(): void
    {
        $r = $this->http->get('/blog/alpha');
        self::assertSame(200, $r->status);
        self::assertStringContainsString('<article>', $r->body);
        self::assertStringContainsString('<h1>Alpha</h1>', $r->body);
        self::assertStringContainsString('<strong>world</strong>', $r->body);
        self::assertStringContainsString('<aside class="related" aria-label="Related posts">', $r->body);
        self::assertStringContainsString('href="/tag/seo"', $r->body);
        self::assertStringContainsString('<time datetime="2026-10-27T09:00:00Z">2026-10-27</time>', $r->body);
    }

    public function testPostBodyScriptIsNeverExecutableMarkup(): void
    {
        $body = $this->http->get('/blog/gamma')->body;
        self::assertStringNotContainsString('<script>alert', $body);
    }

    public function testDraftScheduledAndUnknownContentAre404(): void
    {
        foreach (['/blog/secret-draft', '/blog/coming-later', '/hidden', '/nope', '/blog/nope', '/tag/nothing', '/author/ghost', '/docs/guide/nope', '/docs/guide/cli'] as $path) {
            $r = $this->http->get($path);
            self::assertSame(404, $r->status, $path);
            self::assertStringContainsString('<h1>Page Not Found</h1>', $r->body);
        }
        self::assertSame(404, $this->http->get('/pages/about')->status);
        $past = $this->http->get('/page/9');
        self::assertSame(404, $past->status);
        self::assertStringContainsString('<h1>Page Not Found</h1>', $past->body);
    }

    public function testPageServedAtTopLevelSlug(): void
    {
        $r = $this->http->get('/about');
        self::assertSame(200, $r->status);
        self::assertStringContainsString('<h1>About</h1>', $r->body);
        self::assertStringContainsString('<article>', $r->body);
    }

    public function testTagAndAuthorPages(): void
    {
        $tag = $this->http->get('/tag/seo');
        self::assertSame(200, $tag->status);
        self::assertSame(2, substr_count($tag->body, '<article class="post-item">'));
        $author = $this->http->get('/author/danilo');
        self::assertSame(200, $author->status);
        self::assertStringContainsString('Writes things', $author->body);
        self::assertSame(3, substr_count($author->body, '<article class="post-item">'));
        self::assertSame(404, $this->http->get('/author/quiet')->status, 'no published posts: same 404 as an empty tag');
    }

    public function testDocsPageHasSidebarNavWithCurrentAndPrevNext(): void
    {
        $r = $this->http->get('/docs/guide/config');
        self::assertSame(200, $r->status);
        self::assertStringContainsString('<nav class="docs-nav" aria-label="Docs">', $r->body);
        self::assertStringContainsString('<a href="/docs/guide/config" aria-current="page">Configure</a>', $r->body);
        self::assertStringContainsString('<article class="docs-content">', $r->body);
        self::assertStringContainsString('rel="prev" href="/docs/guide/install"', $r->body);
        self::assertStringContainsString('rel="next" href="/docs/reference/cli"', $r->body);
        self::assertLessThan(strpos($r->body, 'Files Format'), strpos($r->body, '>CLI<'));
    }

    public function testDocsIndexAndSearchRoutesBeatTheSectionSlugPattern(): void
    {
        self::assertSame(200, $this->http->get('/docs')->status);
        $s = $this->http->get('/docs/search', ['q' => 'zebra']);
        self::assertSame(200, $s->status);
        self::assertStringContainsString('/docs/guide/config', $s->body);
        self::assertStringNotContainsString('/blog/alpha', $s->body);
    }

    public function testSiteSearchEscapesTheQueryAndSnippets(): void
    {
        $r = $this->http->get('/search', ['q' => 'zebra']);
        self::assertSame(200, $r->status);
        self::assertStringContainsString('<mark>zebra</mark>', $r->body);
        $x = $this->http->get('/search', ['q' => '"><script>alert(1)</script>']);
        self::assertSame(200, $x->status);
        self::assertStringNotContainsString('<script>alert', $x->body);
        self::assertSame(200, $this->http->get('/search', ['q' => '"'])->status);
        self::assertSame(200, $this->http->get('/search')->status);
    }

    public function testPaginationLinksAppearWhenThereAreMorePosts(): void
    {
        for ($i = 1; $i <= 9; $i++) {
            $this->fx->write("posts/2026-09-0$i-p$i.md", $this->fx->post("P$i", "2026-09-0{$i}T09:00:00Z"));
        }
        $this->fx->reindex();
        $first = (new TestClient($this->fx->app(false)))->get('/');
        self::assertStringContainsString('rel="next" href="/page/2"', $first->body);
        $second = (new TestClient($this->fx->app(false)))->get('/page/2');
        self::assertSame(200, $second->status);
        self::assertStringContainsString('rel="prev" href="/"', $second->body);
    }

    public function testPaginationUrlsAreRoutesAndTheOldQueryFormRedirectsToThem(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $d = sprintf('2026-09-%02d', $i);
            $this->fx->write("posts/$d-p$i.md", $this->fx->post("P$i", "{$d}T09:00:00Z", "tags: [bulk]\n"));
        }
        $this->fx->reindex();
        $http = new TestClient($this->fx->app(false));
        foreach ([['/', '2', '/page/2'], ['/blog', '2', '/blog/page/2'], ['/tag/bulk', '2', '/tag/bulk/page/2'], ['/blog', '1', '/blog'], ['/', '1', '/'], ['/blog', 'junk', '/blog']] as [$path, $n, $to]) {
            $r = $http->get($path, ['page' => $n]);
            self::assertSame(301, $r->status, "$path?page=$n");
            self::assertSame($to, $r->headers['Location'] ?? null, "$path?page=$n");
        }
        foreach (['/page/2', '/blog/page/2', '/tag/bulk/page/2'] as $path) {
            self::assertSame(200, $http->get($path)->status, $path);
        }
        foreach (['/page/1' => '/', '/blog/page/1' => '/blog', '/blog/page/02' => '/blog/page/2', '/tag/bulk/page/1' => '/tag/bulk'] as $from => $to) {
            $r = $http->get($from);
            self::assertSame(301, $r->status, $from);
            self::assertSame($to, $r->headers['Location'] ?? null, $from);
        }
        foreach (['/page/abc', '/page/99', '/blog/page/99', '/page/0', '/tag/bulk/page/99', '/author/danilo/page/99'] as $path) {
            self::assertSame(404, $http->get($path)->status, $path);
        }
    }

    public function testRoutedHeadersAreSane(): void
    {
        $r = $this->http->get('/blog/alpha');
        self::assertStringContainsString('text/html', (string) ($r->headers['Content-Type'] ?? ''));
    }

    public function testAuthorPagePastTheLastPageIs404LikeHomeAndTags(): void
    {
        self::assertSame(200, $this->http->get('/author/danilo')->status);
        self::assertSame(404, $this->http->get('/author/quiet')->status, 'an author with no published posts has no page, like an empty tag');
        self::assertSame(404, $this->http->get('/author/danilo/page/9')->status);
        self::assertSame(404, $this->http->get('/page/9')->status);
        self::assertSame(404, $this->http->get('/tag/cms/page/9')->status);
    }

    public function testPagedListingsCarryThePageNumberInTitleAndDescription(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $d = sprintf('2026-09-%02d', $i);
            $this->fx->write("posts/$d-p$i.md", $this->fx->post("P$i", "{$d}T09:00:00Z", "tags: [bulk]\n"));
        }
        $this->fx->reindex();
        $http = new TestClient($this->fx->app(false));
        $meta = static function (string $html, string $pattern): string {
            return preg_match($pattern, $html, $m) === 1 ? html_entity_decode($m[1]) : '';
        };
        foreach ([['/', '/page/2'], ['/blog', '/blog/page/2'], ['/tag/bulk', '/tag/bulk/page/2'], ['/author/danilo', '/author/danilo/page/2']] as [$first, $second]) {
            $one = $http->get($first)->body;
            $two = $http->get($second)->body;
            self::assertStringNotContainsString('(Page', $meta($one, '#<title>(.*?)</title>#'), $first);
            self::assertStringContainsString(' (Page 2)', $meta($two, '#<title>(.*?)</title>#'), $second);
            self::assertStringContainsString(' (Page 2)', $meta($two, '#property="og:title" content="(.*?)"#'), $second);
            $d1 = $meta($one, '#name="description" content="(.*?)"#');
            $d2 = $meta($two, '#name="description" content="(.*?)"#');
            self::assertNotSame($d1, $d2, "$second needs its own description");
            self::assertStringContainsString('Page 2', $d2, $second);
            self::assertStringNotContainsString('Page', $d1, $first);
        }
    }
}
