<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\CachePurger;
use Kip\Cms\Settings;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class CacheInvalidationTest extends TestCase
{
    private Fixture $fx;
    private TestClient $http;
    private CachePurger $purger;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
        $this->http = new TestClient($this->fx->app());
        $this->purger = CachePurger::fromConfig($this->fx->config());
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function cacheState(string $path, array $query = []): string
    {
        // A fresh client per request: cookieless, so cacheable.
        return (string) (new TestClient($this->fx->app()))->get($path, $query)->headers['X-Kip-Cache'];
    }

    public function testSecondAnonymousGetIsAHit(): void
    {
        self::assertSame('MISS', $this->cacheState('/blog/alpha'));
        self::assertSame('HIT', $this->cacheState('/blog/alpha'));
        self::assertSame('MISS', $this->cacheState('/'));
        self::assertSame('HIT', $this->cacheState('/'));
    }

    public function testNotFoundPagesAreNeverCached(): void
    {
        self::assertSame('MISS', $this->cacheState('/blog/nope'));
        self::assertSame('MISS', $this->cacheState('/blog/nope'));
    }

    public function testExternalEditPlusIndexAndPurgeServesTheNewPage(): void
    {
        $this->cacheState('/blog/alpha');
        $this->cacheState('/');
        $this->cacheState('/about');
        self::assertSame('HIT', $this->cacheState('/blog/alpha'));

        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha Rewritten', '2026-10-27T09:00:00Z', "slug: alpha\ntags: [cms]\n"), 1_700_000_100);
        $report = $this->fx->indexer()->scanChanged();
        self::assertTrue($this->purger->afterIndex($report));

        self::assertSame('MISS', $this->cacheState('/blog/alpha'));
        $body = (new TestClient($this->fx->app()))->get('/blog/alpha')->body;
        self::assertStringContainsString('Alpha Rewritten', $body);
        self::assertSame('MISS', $this->cacheState('/'));
        self::assertStringContainsString('Alpha Rewritten', (new TestClient($this->fx->app()))->get('/')->body);
    }

    public function testPublishingADraftPurgesTheFeedAndLetsThePostResolve(): void
    {
        $this->cacheState('/');
        self::assertSame(404, (new TestClient($this->fx->app()))->get('/blog/secret-draft')->status);
        $this->fx->write('posts/2026-10-30-draft.md', $this->fx->post('Secret Draft', '2026-10-30T09:00:00Z', "tags: [cms]\n"), 1_700_000_200);
        $this->purger->afterIndex($this->fx->indexer()->scanChanged());
        self::assertSame('MISS', $this->cacheState('/'));
        self::assertStringContainsString('Secret Draft', (new TestClient($this->fx->app()))->get('/')->body);
        self::assertSame(200, (new TestClient($this->fx->app()))->get('/blog/secret-draft')->status);
    }

    public function testAnUnchangedIndexPassKeepsTheCacheWarm(): void
    {
        $this->cacheState('/blog/alpha');
        self::assertFalse($this->purger->afterIndex($this->fx->indexer()->scanChanged()));
        self::assertSame('HIT', $this->cacheState('/blog/alpha'));
    }

    public function testSettingsChangeClearsEveryPageIncludingTableLessOnes(): void
    {
        $settings = new Settings($this->fx->content);
        // First sighting stores the baseline hash.
        $this->purger->syncSettings($this->fx->pdo(), $settings);
        $this->cacheState('/robots.txt');
        $this->cacheState('/blog/alpha');
        self::assertSame('HIT', $this->cacheState('/robots.txt'));
        self::assertFalse($this->purger->syncSettings($this->fx->pdo(), $settings));
        self::assertSame('HIT', $this->cacheState('/blog/alpha'));

        $this->fx->write('settings.json', json_encode(['name' => 'Renamed Site']), 1_700_000_300);
        self::assertTrue($this->purger->syncSettings($this->fx->pdo(), $settings));

        self::assertSame('MISS', $this->cacheState('/robots.txt'));
        self::assertSame('MISS', $this->cacheState('/blog/alpha'));
        self::assertStringContainsString('Renamed Site', (new TestClient($this->fx->app()))->get('/blog/alpha')->body);
    }

    public function testNoCacheConfiguredIsANoOp(): void
    {
        $none = CachePurger::fromConfig($this->fx->config(false));
        $none->purgeAll();
        $none->purgeContent();
        self::assertFalse($none->afterIndex(new \Kip\Cms\IndexReport()));
        $this->addToAssertionCount(1);
    }
}
