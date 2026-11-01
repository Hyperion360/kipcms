<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\CachePurger;
use Kip\Cms\Redirects;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Http\Request;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** Paths the router never matches (a dot, a capital letter) reach the redirect table through the app's not-found hook. */
final class LegacyRedirectsTest extends TestCase
{
    private Fixture $fx;
    private Redirects $r;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
        $this->r = new Redirects($this->fx->pdo(), CachePurger::fromConfig($this->fx->config()));
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function http(): TestClient
    {
        return new TestClient($this->fx->app());
    }

    public function testADottedLegacyPathRedirects(): void
    {
        $this->r->put('/old.html', '/blog/alpha');
        $r = $this->http()->get('/old.html');
        self::assertSame(301, $r->status);
        self::assertSame('/blog/alpha', $r->headers['Location']);
    }

    public function testACapitalisedLegacyPathRedirectsAndKeepsItsQuerySuffix(): void
    {
        $this->r->put('/About', '/about?utm_source=old#top', 302);
        $r = $this->http()->get('/About/');
        self::assertSame(302, $r->status);
        self::assertSame('/about?utm_source=old#top', $r->headers['Location']);
    }

    public function testHeadRedirectsToo(): void
    {
        $this->r->put('/old.html', '/about');
        self::assertSame(301, $this->http()->request('HEAD', '/old.html')->status);
    }

    public function testAMissStillGetsTheUnchanged404(): void
    {
        $r = $this->http()->get('/nothing.html');
        self::assertSame(404, $r->status);
        self::assertStringContainsString('<h1>Page Not Found</h1>', $r->body, 'the site 404 page, the same one every other miss gets');
    }

    public function testAPostToARedirectedPathIsNotRedirected(): void
    {
        $this->r->put('/old.html', '/about');
        foreach (['POST', 'PUT', 'DELETE'] as $verb) {
            $r = $this->http()->request($verb, '/old.html');
            self::assertNotSame(301, $r->status, $verb);
            self::assertArrayNotHasKey('Location', $r->headers, $verb);
        }
    }

    public function testASingleHopIsStoredSoNothingChains(): void
    {
        $this->r->put('/old.html', '/older.html');
        $this->r->put('/older.html', '/about');
        self::assertSame('/about', $this->http()->get('/old.html')->headers['Location']);
    }

    public function testAMissCostsOneIndexedLookup(): void
    {
        $pdo = new class ('sqlite:' . $this->fx->data . '/cms.sqlite') extends \PDO {
            /** @var list<string> */
            public array $sql = [];

            #[\ReturnTypeWillChange]
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->sql[] = $query;
                return parent::prepare($query, $options);
            }
        };
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $redirects = new Redirects($pdo);
        self::assertNull($redirects->response(new Request('GET', '/gone.html', [], [], [])));
        self::assertCount(1, $pdo->sql);
        $plan = $this->fx->pdo()->query('EXPLAIN QUERY PLAN ' . $pdo->sql[0])->fetchAll();
        self::assertStringContainsString('USING INDEX', implode(' ', array_column($plan, 'detail')));
    }
}
