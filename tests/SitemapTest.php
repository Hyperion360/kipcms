<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Query;
use Kip\Cms\Sitemap;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Database;
use PHPUnit\Framework\TestCase;

final class SitemapTest extends TestCase
{
    private const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const BASE = 'https://x.test';

    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha', '2026-10-27T09:00:00Z', "tags: [cms, seo]\nupdated_at: 2026-11-02T08:30:00Z\n"));
        $this->fx->write('posts/2026-10-31-hush.md', $this->fx->post('Hush', '2026-10-31T09:00:00Z', "tags: [secret-tag]\nnoindex: true\n"));
        $this->fx->reindex();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return array<string, string> loc => lastmod ('' when absent) */
    private function urls(string $tz = 'UTC'): array
    {
        $rows = (new Query(new Database('sqlite:' . $this->fx->data . '/cms.sqlite')))->sitemapRows();
        $xml = simplexml_load_string(Sitemap::xml($rows, self::BASE, $tz));
        self::assertNotFalse($xml);
        self::assertSame(self::NS, $xml->getNamespaces()[''] ?? null);
        self::assertSame('urlset', $xml->getName());
        $out = [];
        foreach ($xml->children(self::NS) as $url) {
            $out[(string) $url->loc] = (string) ($url->lastmod ?? '');
        }
        return $out;
    }

    public function testListsEveryPublishedIndexableUrlAndNothingElse(): void
    {
        $locs = array_keys($this->urls());
        self::assertEqualsCanonicalizing([
            'https://x.test/', 'https://x.test/blog/alpha', 'https://x.test/blog/beta', 'https://x.test/blog/gamma', 'https://x.test/about',
            'https://x.test/docs/guide/install', 'https://x.test/docs/guide/config', 'https://x.test/docs/reference/cli', 'https://x.test/docs/reference/api',
            'https://x.test/tag/cms', 'https://x.test/tag/seo', 'https://x.test/author/danilo',
        ], $locs);
    }

    public function testDraftsScheduledAndNoindexAreAbsent(): void
    {
        $xml = implode("\n", array_keys($this->urls()));
        foreach (['secret-draft', 'coming-later', 'hidden', 'hush', 'secret-tag', '/author/quiet'] as $absent) {
            self::assertStringNotContainsString($absent, $xml);
        }
    }

    public function testNoindexIsInTheRobotsMetaAndOutOfTheSitemapTogether(): void
    {
        $post = (new Query(new Database('sqlite:' . $this->fx->data . '/cms.sqlite')))->post('hush');
        self::assertNotNull($post);
        self::assertSame(1, (int) $post['noindex']);
        self::assertStringContainsString('<meta name="robots" content="noindex">', \Kip\Cms\Seo\Meta::tags(['title' => 'Hush', 'noindex' => (int) $post['noindex'] === 1]));
        self::assertArrayNotHasKey('https://x.test/blog/hush', $this->urls());
    }

    public function testLastmodIsUpdatedAtAndFallsBackToPublishedAt(): void
    {
        $urls = $this->urls();
        self::assertSame('2026-11-02T08:30:00+00:00', $urls['https://x.test/blog/alpha']);
        self::assertSame('2026-10-28T09:00:00+00:00', $urls['https://x.test/blog/beta']);
        self::assertSame('', $urls['https://x.test/about']);
    }

    public function testLastmodUsesTheSiteTimezone(): void
    {
        self::assertSame('2026-11-02T02:30:00-06:00', $this->urls('America/Chicago')['https://x.test/blog/alpha']);
    }

    public function testHomeLastmodIsTheNewestIndexablePost(): void
    {
        self::assertSame('2026-10-29T09:00:00+00:00', $this->urls()['https://x.test/']);
    }

    public function testOutputIsStableAndSorted(): void
    {
        $a = array_keys($this->urls());
        $sorted = $a;
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $a);
        self::assertSame($this->urls(), $this->urls());
    }

    public function testHostileSlugCharactersAreEscaped(): void
    {
        $xml = Sitemap::xml([['kind' => 'tag', 'a' => 'a&b<c>', 'b' => '', 'c' => '', 'lastmod' => '', 'pub' => '']], self::BASE);
        self::assertNotFalse(simplexml_load_string($xml));
        self::assertStringContainsString('a&amp;b&lt;c&gt;', $xml);
    }

    public function testSitemapStatementDoesNotScanTheContentIndexForContentRows(): void
    {
        [$sql, $params] = Query::sitemapSql();
        $stmt = $this->fx->pdo()->prepare('EXPLAIN QUERY PLAN ' . $sql);
        $stmt->execute($params);
        $plan = implode("\n", array_map(static fn(array $r): string => (string) $r['detail'], $stmt->fetchAll(\PDO::FETCH_ASSOC)));
        self::assertStringContainsString('idx_content_feed', $plan);
        foreach (explode("\n", $plan) as $line) {
            if (str_starts_with($line, 'SCAN ')) {
                self::assertStringContainsString('INDEX', $line, "full table scan: $line");
            }
        }
    }
}
