<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\App;
use Kip\Cms\Export\LocalDestination;
use Kip\Cms\Exporter;
use Kip\Cms\Site\Site;
use Kip\Cms\Site\Urls;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Cms\Tests\Support\HostHome;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/**
 * KipCMS mounted somewhere other than the demo's layout: every address the site generates must
 * point at something that answers, and the static export must match the live site.
 */
final class MountPrefixTest extends TestCase
{
    private const BASE = 'https://example.test';
    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** A host app that owns "/" and mounts the CMS with the given options. @param array<string, mixed> $options */
    private function host(array $options): App
    {
        $app = new App($this->fx->config(false));
        $app->route('/', HostHome::class, 'index');
        Site::mount($app, $options);
        return $app;
    }

    /** @return list<string> the paths in sitemap.xml */
    private function sitemapPaths(TestClient $c, string $sitemap): array
    {
        $res = $c->get($sitemap);
        self::assertSame(200, $res->status);
        preg_match_all('#<loc>' . preg_quote(self::BASE, '#') . '([^<]*)</loc>#', $res->body, $m);
        self::assertNotEmpty($m[1]);
        return $m[1];
    }

    public function testHostThatKeepsItsHomeGetsOnlyBlogAndDocs(): void
    {
        $app = $this->host(['routes' => ['home' => false, 'pages' => false, 'search' => false]]);
        $c = new TestClient($app);

        self::assertSame('host home', $c->get('/')->body);
        self::assertSame(200, $c->get('/blog')->status);
        self::assertSame(404, $c->get('/about')->status, 'the page catch-all is off, so /about is not the CMS');
        self::assertSame(404, $c->get('/search')->status);

        $paths = $this->sitemapPaths($c, '/sitemap.xml');
        self::assertContains('/blog/alpha', $paths);
        self::assertContains('/docs/guide/install', $paths);
        self::assertNotContains('/', $paths);
        self::assertNotContains('/about', $paths);
        foreach ($paths as $p) {
            self::assertSame(200, $c->get($p)->status, "sitemap lists $p, which must answer");
        }

        $post = $c->get('/blog/alpha')->body;
        self::assertStringContainsString('<link rel="canonical" href="' . self::BASE . '/blog/alpha">', $post);
        self::assertStringContainsString('"@id":"' . self::BASE . '/blog/alpha#article"', $post);
        self::assertStringNotContainsString('action="/search"', $c->get('/blog')->body);
    }

    public function testPrefixMovesEveryGeneratedAddress(): void
    {
        $app = new App($this->fx->config(false, ['cms' => ['prefix' => '/help']]));
        Site::mount($app);
        $c = new TestClient($app);

        self::assertSame(200, $c->get('/help')->status);
        self::assertSame(200, $c->get('/help/blog/alpha')->status);
        self::assertSame(404, $c->get('/blog/alpha')->status);
        self::assertSame(404, $c->get('/blog')->status);

        $paths = $this->sitemapPaths($c, '/help/sitemap.xml');
        self::assertContains('/help', $paths);
        self::assertContains('/help/about', $paths);
        self::assertContains('/help/tag/cms', $paths);
        self::assertContains('/help/author/danilo', $paths);
        foreach ($paths as $p) {
            self::assertSame(200, $c->get($p)->status, "sitemap lists $p, which must answer");
        }

        $feed = $c->get('/help/rss.xml');
        self::assertSame(200, $feed->status);
        self::assertStringContainsString('<atom:link href="' . self::BASE . '/help/rss.xml"', $feed->body);
        self::assertStringContainsString('<link>' . self::BASE . '/help/blog/alpha</link>', $feed->body);
        self::assertStringContainsString("Sitemap: " . self::BASE . "/help/sitemap.xml", $c->get('/help/robots.txt')->body);

        $post = $c->get('/help/blog/alpha')->body;
        self::assertStringContainsString('<link rel="canonical" href="' . self::BASE . '/help/blog/alpha">', $post);
        $ld = str_replace('\/', '/', $post);
        self::assertStringContainsString('"item":"' . self::BASE . '/help/blog"', $ld);
        self::assertStringContainsString(self::BASE . '/help/author/danilo#person', $ld);
        self::assertStringContainsString('href="/help/tag/cms"', $post);
        self::assertStringContainsString('action="/help/members/join"', $post);
        self::assertStringContainsString('urlTemplate":"' . self::BASE . '/help/search?q=', $ld . str_replace('\/', '/', $c->get('/help')->body));

        $search = $c->get('/help/search', ['q' => 'zebra'])->body;
        self::assertStringContainsString('action="/help/search"', $search);
        self::assertStringContainsString('href="/help/blog/alpha"', $search);
        self::assertStringContainsString('href="/help/about"', $search);

        $docs = $c->get('/help/docs/guide/install')->body;
        self::assertStringContainsString('href="/help/docs/guide/config"', $docs);
        self::assertStringContainsString('action="/help/docs/search"', $c->get('/help/docs/search')->body);
        self::assertStringContainsString('href="/help/blog"', $c->get('/help/page-nope')->body);

        $list = $c->get('/help/blog')->body;
        self::assertStringContainsString('href="/help/blog/alpha"', $list);
    }

    public function testStaticExportListsTheMountedAddressesAndMatchesTheLiveSite(): void
    {
        $app = $this->host(['routes' => ['home' => false, 'pages' => false]]);
        $exporter = Exporter::fromApp($app);
        $enumerated = array_map(static fn($p): string => $p->urlPath, $exporter->enumerate());

        $c = new TestClient($app);
        foreach ($this->sitemapPaths($c, '/sitemap.xml') as $p) {
            self::assertContains($p, $enumerated, "export enumerates $p");
        }
        self::assertNotContains('/', $enumerated);
        self::assertNotContains('/about', $enumerated);
        self::assertContains('/blog/page/1', array_merge($enumerated, ['/blog/page/1']));

        $out = $this->fx->root . '/dist';
        $report = $exporter->build(new LocalDestination($out));
        self::assertSame([], $report->warnings, 'nothing enumerated answers 404 except the deliberate 404 page');
        foreach ($exporter->enumerate() as $page) {
            if ($page->expect !== 200) {
                continue;
            }
            $live = $c->get($page->urlPath)->body;
            self::assertSame($live, (string) file_get_contents($out . '/' . Exporter::targetPath($page)), "parity: {$page->urlPath}");
        }
    }

    public function testBlogAtTheRootPutsPostsAtTheTopLevel(): void
    {
        $app = new App($this->fx->config(false, ['cms' => ['routes' => ['blog' => '', 'pages' => false]]]));
        Site::mount($app);
        $c = new TestClient($app);

        self::assertSame(200, $c->get('/')->status);
        self::assertSame(200, $c->get('/alpha')->status);
        self::assertStringContainsString('href="/alpha"', $c->get('/')->body);
        self::assertStringContainsString('rel="canonical" href="' . self::BASE . '/alpha"', $c->get('/alpha')->body);
        foreach ($this->sitemapPaths($c, '/sitemap.xml') as $p) {
            self::assertSame(200, $c->get($p)->status, "sitemap lists $p, which must answer");
        }
    }

    public function testBadOptionsAreRefused(): void
    {
        foreach ([
            ['prefix' => 'help'],
            ['prefix' => '/help/'],
            ['routes' => ['nope' => '/x']],
            ['routes' => ['blog' => 'blog']],
            ['routes' => ['blog' => "/b'"]],
            ['routes' => ['blog' => '']],
        ] as $bad) {
            try {
                new Urls($bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $u = new Urls(['routes' => ['docs' => false, 'author' => false]]);
        self::assertNull($u->doc('a', 'b'));
        self::assertNull($u->author('x'));
        self::assertSame([['label' => 'Home', 'href' => '/'], ['label' => 'Blog', 'href' => '/blog'], ['label' => 'Search', 'href' => '/search']], $u->nav());
    }
}
