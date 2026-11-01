<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Export\Page;
use Kip\Cms\Exporter;
use Kip\Cms\Redirects;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/**
 * The shipped demo/content, end to end through the kernel: every public route answers, every HTML
 * page has a complete head, and the sitemap and feed parse. The content is copied into a temp site
 * so nothing is written under demo/.
 */
final class DemoSmokeTest extends TestCase
{
    private Fixture $fx;
    private TestClient $http;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        self::copyTree(dirname(__DIR__) . '/demo/content', $this->fx->content);
        $this->fx->reindex();
        $this->http = new TestClient($this->fx->app());
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($to)) {
            mkdir($to, 0775, true);
        }
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            is_dir("$from/$name") ? self::copyTree("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
        }
    }

    /** @return list<Page> */
    private function pages(): array
    {
        $app = $this->fx->app(false);
        $exporter = new Exporter($this->fx->pdo(), new Redirects($this->fx->pdo()), Exporter::kernelRenderer($app));
        return array_values(iterator_to_array($exporter->enumerate(), false));
    }

    public function testTheSeedContentPassesThePublishGate(): void
    {
        $m = \Kip\Cms\Maintenance::fromConfig($this->fx->config(false));
        $report = $m->reindex();
        self::assertSame([], $m->validate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->collected());
        self::assertSame([], $report->errors);
        self::assertSame([], $report->collisions);
    }

    public function testEveryPublicRouteAnswersAsExpected(): void
    {
        $pages = $this->pages();
        $paths = array_map(static fn(Page $p): string => $p->urlPath, $pages);
        foreach (['/', '/blog', '/blog/hello-world', '/blog/files-first', '/about', '/contact', '/docs/guide/start', '/docs/guide/deploy', '/author/danilo', '/tag/intro', '/sitemap.xml', '/rss.xml', '/robots.txt'] as $expected) {
            self::assertContains($expected, $paths, "enumerated: $expected");
        }
        foreach ($pages as $page) {
            $r = $this->http->get($page->request(), $page->query);
            self::assertSame($page->expect, $r->status, $page->urlPath);
        }
    }

    public function testEveryIndexablePageHasACompleteHead(): void
    {
        $checked = 0;
        foreach ($this->pages() as $page) {
            $r = $this->http->get($page->request(), $page->query);
            if ($page->expect !== 200 || !str_contains((string) ($r->headers['Content-Type'] ?? ''), 'text/html')) {
                continue;
            }
            $body = $r->body;
            self::assertSame(1, preg_match('#<title>[^<]+</title>#', $body), "title: {$page->urlPath}");
            self::assertSame(1, preg_match('#<meta name="description" content="[^"]+"#', $body), "description: {$page->urlPath}");
            self::assertSame(1, preg_match('#<link rel="canonical" href="http://localhost:8080[^"]*"#', $body), "canonical: {$page->urlPath}");
            self::assertSame(1, preg_match('#<meta property="og:title" content="[^"]+"#', $body), "og:title: {$page->urlPath}");
            self::assertSame(1, preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $body, $m), "one ld+json: {$page->urlPath}");
            $graph = json_decode($m[1][0], true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($graph['@graph'] ?? null, "graph: {$page->urlPath}");
            $checked++;
        }
        self::assertGreaterThanOrEqual(10, $checked);
    }

    public function testSitemapAndFeedAreValidAndLeaveOutTheScheduledPost(): void
    {
        $sitemap = $this->http->get('/sitemap.xml');
        $xml = simplexml_load_string($sitemap->body);
        self::assertNotFalse($xml);
        self::assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $xml->getNamespaces()[''] ?? null);
        self::assertGreaterThanOrEqual(10, count($xml->children('http://www.sitemaps.org/schemas/sitemap/0.9')));
        self::assertStringContainsString('http://localhost:8080/blog/files-first', $sitemap->body);

        $feed = $this->http->get('/rss.xml');
        $rss = simplexml_load_string($feed->body);
        self::assertNotFalse($rss);
        self::assertSame('2.0', (string) $rss['version']);
        self::assertCount(2, $rss->channel->item);

        foreach ([$sitemap->body, $feed->body, $this->http->get('/blog')->body] as $body) {
            self::assertStringNotContainsString('coming-soon', $body);
        }
        self::assertSame(404, $this->http->get('/blog/coming-soon')->status);
    }
}
