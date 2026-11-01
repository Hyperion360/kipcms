<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class SeoHeadTest extends TestCase
{
    private Fixture $fx;
    private TestClient $http;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha', '2026-10-27T09:00:00Z', "tags: [cms, seo]\nupdated_at: 2026-11-02T08:30:00Z\nog_image: media/2026/10/banner.jpg\n", "Hello **world** with a searchable zebra.\n"));
        $this->fx->write('posts/2026-10-31-hush.md', $this->fx->post('Hush', '2026-10-31T09:00:00Z', "noindex: true\n"));
        $this->fx->reindex();
        $this->http = new TestClient($this->fx->app());
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function head(string $body): string
    {
        $start = strpos($body, '</title>');
        $end = strpos($body, '<link rel="icon"');
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        return substr($body, $start + strlen('</title>'), $end - $start - strlen('</title>'));
    }

    /** @return list<string> */
    private function identities(string $head): array
    {
        preg_match_all('#<(?:meta|link) (?:name|property|rel)="([^"]+)"#', $head, $m);
        return $m[1];
    }

    /** @return array<string, mixed> */
    private function graph(string $body): array
    {
        self::assertSame(1, preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $body, $m), 'exactly one ld+json block');
        $d = json_decode($m[1][0], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($d);
        return $d;
    }

    /** @return list<string> */
    private function types(string $body): array
    {
        return array_column($this->graph($body)['@graph'], '@type');
    }

    public function testPostHeadHasTheExactTagSetAndOneJsonLdBlock(): void
    {
        $body = $this->http->get('/blog/alpha')->body;
        self::assertSame([
            'description', 'canonical', 'og:title', 'og:description', 'og:type', 'og:url', 'og:site_name', 'og:image', 'twitter:card',
            'article:published_time', 'article:modified_time',
        ], $this->identities($this->head($body)));
        self::assertStringContainsString('<link rel="canonical" href="https://example.test/blog/alpha">', $body);
        self::assertStringContainsString('<meta property="og:image" content="https://example.test/media/2026/10/banner.jpg">', $body);
        self::assertStringContainsString('<meta property="article:modified_time" content="2026-11-02T08:30:00+00:00">', $body);
        self::assertSame(['BlogPosting', 'Person', 'Organization', 'BreadcrumbList'], $this->types($body));
        $crumbs = $this->graph($body)['@graph'][3]['itemListElement'];
        self::assertSame(['Home', 'Blog', 'Alpha'], array_column($crumbs, 'name'));
    }

    public function testEveryPageTypeCarriesTheHeadContract(): void
    {
        $listing = ['description', 'canonical', 'og:title', 'og:description', 'og:type', 'og:url', 'og:site_name', 'twitter:card'];
        $expected = [
            '/' => [$listing, ['WebSite', 'Organization']],
            '/blog' => [$listing, ['CollectionPage', 'BreadcrumbList']],
            '/about' => [$listing, ['WebPage', 'BreadcrumbList']],
            '/tag/cms' => [$listing, ['CollectionPage', 'BreadcrumbList']],
            '/author/danilo' => [$listing, ['Person']],
            '/docs' => [$listing, ['CollectionPage', 'BreadcrumbList']],
            '/docs/guide/install' => [[...$listing, 'article:published_time'], ['TechArticle', 'Organization', 'BreadcrumbList']],
        ];
        // docs fixtures carry no published_at, so the article times are absent; assert on what is there
        foreach ($expected as $path => [$tags, $types]) {
            $body = $this->http->get($path)->body;
            $got = $this->identities($this->head($body));
            self::assertSame($types, $this->types($body), $path);
            self::assertSame(array_values(array_diff($tags, $path === '/docs/guide/install' ? ['article:published_time'] : [])), $got, $path);
        }
    }

    public function testDocsBreadcrumbsRunHomeDocsSectionPage(): void
    {
        $g = $this->graph($this->http->get('/docs/guide/install')->body)['@graph'];
        $list = array_values(array_filter($g, static fn(array $n): bool => $n['@type'] === 'BreadcrumbList'))[0]['itemListElement'];
        self::assertSame(['Home', 'Docs', 'guide', 'Install'], array_column($list, 'name'));
    }

    public function testSearchAndNotFoundAreNoindexWithoutCanonicalForErrors(): void
    {
        $search = $this->http->get('/search', ['q' => 'zebra'])->body;
        self::assertStringContainsString('<meta name="robots" content="noindex">', $search);
        self::assertStringContainsString('<link rel="canonical" href="https://example.test/search">', $search);
        $missing = $this->http->get('/nope')->body;
        self::assertStringContainsString('<meta name="robots" content="noindex">', $missing);
        self::assertStringNotContainsString('canonical', $missing);
        self::assertStringNotContainsString('ld+json', $missing);
    }

    public function testHomeSearchActionPointsAtTheSiteSearchRoute(): void
    {
        $site = $this->graph($this->http->get('/')->body)['@graph'][0];
        self::assertSame('https://example.test/search?q={search_term_string}', $site['potentialAction']['target']['urlTemplate']);
        self::assertSame(200, $this->http->get('/search', ['q' => 'zebra'])->status);
    }

    public function testPaginatedListingsCanonicalizeToTheirOwnPage(): void
    {
        for ($i = 1; $i <= 9; $i++) {
            $this->fx->write("posts/2026-09-0$i-p$i.md", $this->fx->post("P$i", "2026-09-0{$i}T09:00:00Z"));
        }
        $this->fx->reindex();
        $http = new TestClient($this->fx->app(false));
        self::assertStringContainsString('<link rel="canonical" href="https://example.test/blog?page=2">', $http->get('/blog', ['page' => '2'])->body);
        self::assertStringContainsString('<link rel="canonical" href="https://example.test/blog">', $http->get('/blog')->body);
    }

    public function testAuthorIdMatchesOnPostAndAuthorPages(): void
    {
        $post = array_values(array_filter($this->graph($this->http->get('/blog/alpha')->body)['@graph'], static fn(array $n): bool => $n['@type'] === 'Person'))[0];
        $author = $this->graph($this->http->get('/author/danilo')->body)['@graph'][0];
        self::assertSame('Person', $author['@type']);
        self::assertSame($post['@id'], $author['@id']);
        self::assertSame('https://example.test/author/danilo#person', $author['@id']);
        self::assertSame(['https://example.com'], $author['sameAs']);
    }

    public function testSettingsFlipThePublisherType(): void
    {
        self::assertSame(['WebSite', 'Organization'], $this->types($this->http->get('/')->body));
        $this->fx->write('settings.json', json_encode(['name' => 'Demo Site', 'base_url' => 'https://example.test', 'org_type' => 'Person', 'org_name' => 'Danilo'], JSON_THROW_ON_ERROR), 1_700_000_500);
        $home = $this->graph((new TestClient($this->fx->app(false)))->get('/')->body)['@graph'];
        self::assertSame(['WebSite', 'Person'], array_column($home, '@type'));
        self::assertSame('Danilo', $home[1]['name']);
    }

    public function testHeadBlockIsByteIdenticalAcrossACacheMissAndHit(): void
    {
        foreach (['/', '/blog/alpha', '/about', '/tag/cms', '/author/danilo', '/docs/guide/install'] as $path) {
            $first = $this->http->get($path);
            $second = $this->http->get($path);
            self::assertSame('MISS', $first->headers['X-Kip-Cache'], $path);
            self::assertSame('HIT', $second->headers['X-Kip-Cache'], $path);
            $head = $this->head($first->body);
            self::assertStringContainsString('application/ld+json', $head);
            self::assertSame($head, $this->head($second->body), $path);
        }
    }

    public function testNoindexIsInTheHeadAndOutOfTheSitemap(): void
    {
        $body = $this->http->get('/blog/hush')->body;
        self::assertStringContainsString('<meta name="robots" content="noindex">', $body);
        self::assertStringNotContainsString('/blog/hush', $this->http->get('/sitemap.xml')->body);
        self::assertStringNotContainsString('<meta name="robots"', $this->http->get('/blog/alpha')->body);
        self::assertStringContainsString('/blog/alpha', $this->http->get('/sitemap.xml')->body);
    }

    public function testHostileTitleCannotBreakTheHeadOrTheScriptBlock(): void
    {
        $evil = '</script><script>alert(1)</script><!-- "x" & \'y\'';
        $this->fx->write('posts/2026-10-31-evil.md', "---\ntitle: " . json_encode($evil, JSON_UNESCAPED_SLASHES) . "\nslug: evil\nstatus: published\npublished_at: 2026-10-31T09:00:00Z\nauthor: danilo\nsummary: " . json_encode($evil, JSON_UNESCAPED_SLASHES) . "\n---\nBody.\n");
        $this->fx->reindex();
        $body = (new TestClient($this->fx->app(false)))->get('/blog/evil')->body;
        self::assertSame(1, substr_count($body, '<script'));
        self::assertSame($evil, $this->graph($body)['@graph'][0]['headline']);
        self::assertStringNotContainsString('<script>alert', $body);
        self::assertStringContainsString('content="&lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt;&lt;!-- &quot;x&quot; &amp; &#039;y&#039;"', $body);
    }

    public function testWithoutBaseUrlThereAreNoAbsoluteUrlsAndSitemapAnd404(): void
    {
        $this->fx->write('settings.json', json_encode(['name' => 'Demo Site'], JSON_THROW_ON_ERROR), 1_700_000_500);
        $http = new TestClient($this->fx->app(false));
        $body = $http->get('/blog/alpha')->body;
        self::assertStringNotContainsString('canonical', $body);
        self::assertStringNotContainsString('ld+json', $body);
        self::assertSame(404, $http->get('/sitemap.xml')->status);
        self::assertSame(404, $http->get('/rss.xml')->status);
        $robots = $http->get('/robots.txt');
        self::assertSame(200, $robots->status);
        self::assertStringNotContainsString('Sitemap', $robots->body);
    }

    public function testSitemapRssAndRobotsRoutesBeatThePageSlugRoute(): void
    {
        $sm = $this->http->get('/sitemap.xml');
        self::assertSame(200, $sm->status);
        self::assertStringContainsString('application/xml', (string) $sm->headers['Content-Type']);
        $xml = simplexml_load_string($sm->body);
        self::assertNotFalse($xml);
        self::assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $xml->getNamespaces()[''] ?? null);

        $rss = $this->http->get('/rss.xml');
        self::assertSame(200, $rss->status);
        self::assertStringContainsString('application/rss+xml', (string) $rss->headers['Content-Type']);
        self::assertNotFalse(simplexml_load_string($rss->body));

        $robots = $this->http->get('/robots.txt');
        self::assertSame(200, $robots->status);
        self::assertStringContainsString('text/plain', (string) $robots->headers['Content-Type']);
        self::assertStringContainsString('Sitemap: https://example.test/sitemap.xml', $robots->body);
    }

    public function testSitemapAndFeedAreCachedAndPurgedWhenContentChanges(): void
    {
        foreach (['/sitemap.xml', '/rss.xml'] as $path) {
            self::assertSame('MISS', $this->http->get($path)->headers['X-Kip-Cache']);
            self::assertSame('HIT', $this->http->get($path)->headers['X-Kip-Cache']);
        }
        $this->fx->write('posts/2026-10-31-fresh.md', $this->fx->post('Fresh', '2026-10-31T10:00:00Z'));
        $this->fx->indexer()->scanChanged();
        \Kip\Cms\CachePurger::fromConfig($this->fx->config())->purgeContent();
        $sm = $this->http->get('/sitemap.xml');
        self::assertSame('MISS', $sm->headers['X-Kip-Cache']);
        self::assertStringContainsString('/blog/fresh', $sm->body);
        self::assertStringContainsString('/blog/fresh', $this->http->get('/rss.xml')->body);
    }

    public function testHomeJsonLdPublisherUsesSettingsLogoAndSameAs(): void
    {
        $this->fx->write('settings.json', json_encode([
            'name' => 'Demo Site', 'description' => 'A demo.', 'base_url' => 'https://example.test',
            'logo' => 'https://example.test/logo.png', 'same_as' => ['https://social.test/demo', 'javascript:alert(1)', 'https://x.test/</script>'],
        ], JSON_THROW_ON_ERROR));
        $body = (new TestClient($this->fx->app()))->get('/')->body;
        $nodes = array_column($this->graph($body)['@graph'], null, '@type');
        self::assertSame('https://example.test/logo.png', $nodes['Organization']['logo']['url']);
        self::assertSame(['https://social.test/demo'], $nodes['Organization']['sameAs']);
    }
}
