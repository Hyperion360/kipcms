<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Gsc;
use Kip\Cms\GscApiSource;
use Kip\Cms\GscException;
use Kip\Cms\GscSource;
use Kip\Cms\GscTransport;
use Kip\Cms\Performance;
use Kip\Cms\Tests\Support\AdminHelpers;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** Every source here is a fixture or a fake: nothing in this file can reach a network. */
final class GscTest extends TestCase
{
    use AdminHelpers;

    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return array{pages: list<array<string, mixed>>, queries: list<array<string, mixed>>} */
    private static function day(): array
    {
        $dir = __DIR__ . '/fixtures/gsc';
        return [
            'pages' => json_decode((string) file_get_contents("$dir/day-pages.json"), true, 512, JSON_THROW_ON_ERROR),
            'queries' => json_decode((string) file_get_contents("$dir/day-queries.json"), true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    private function source(?\Closure $on = null): GscSource
    {
        return new class (self::day(), $on) implements GscSource {
            /** @var list<string> */
            public array $asked = [];

            public function __construct(private readonly array $data, private readonly ?\Closure $on)
            {
            }

            public function day(string $date): array
            {
                $this->asked[] = $date;
                if ($this->on !== null) {
                    ($this->on)($date);
                }
                return $this->data;
            }
        };
    }

    /** "Now" is 2026-10-30 12:00 UTC, so yesterday is 2026-10-29. */
    private function gsc(GscSource $source): Gsc
    {
        return new Gsc($this->fx->pdo(), $source, 'https://example.test', static fn(): int => 1_793_361_600);
    }

    public function testFetchingADateTwiceStoresItOnce(): void
    {
        $gsc = $this->gsc($this->source());
        self::assertSame(['2026-10-28' => ['pages' => 2, 'queries' => 1]], $gsc->fetch('2026-10-28'));
        $gsc->fetch('2026-10-28');

        $pdo = $this->fx->pdo();
        self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM gsc_pages')->fetchColumn());
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM gsc_queries')->fetchColumn());
        // Two URLs for one page add up (clicks and impressions sum, position is impression weighted).
        $alpha = $pdo->query("SELECT * FROM gsc_pages WHERE path = '/blog/alpha'")->fetch();
        self::assertSame(15, (int) $alpha['clicks']);
        self::assertSame(200, (int) $alpha['impressions']);
        self::assertEqualsWithDelta(6.0, (float) $alpha['position'], 0.001);
        self::assertEqualsWithDelta(0.075, (float) $alpha['ctr'], 0.001);
        // A query string is dropped, another host is ignored, a blank query is skipped.
        self::assertSame(3, (int) $pdo->query("SELECT clicks FROM gsc_pages WHERE path = '/about'")->fetchColumn());
        self::assertFalse($pdo->query("SELECT 1 FROM gsc_pages WHERE clicks = 99")->fetchColumn());
    }

    public function testRefetchReplacesTheDay(): void
    {
        $this->gsc($this->source())->fetch('2026-10-28');
        $this->fx->pdo()->exec("INSERT INTO gsc_pages VALUES ('2026-10-28', '/stale', 1, 1, 1.0, 1.0)");
        $this->gsc($this->source())->fetch('2026-10-28');
        self::assertFalse($this->fx->pdo()->query("SELECT 1 FROM gsc_pages WHERE path = '/stale'")->fetchColumn());
    }

    public function testWatermarkMovesForwardAndCatchUpFillsTheGap(): void
    {
        $source = $this->source();
        $gsc = $this->gsc($source);
        $gsc->fetch();
        self::assertSame(['2026-10-29'], $source->asked);
        self::assertSame('2026-10-29', $gsc->status()['watermark']);

        // An older date never pulls the watermark back.
        $gsc->fetch('2026-10-20');
        self::assertSame('2026-10-29', $gsc->status()['watermark']);

        $this->fx->pdo()->exec("UPDATE cms_meta SET v = '2026-10-25' WHERE k = 'gsc_watermark'");
        $source->asked = [];
        $gsc->fetch();
        self::assertSame(['2026-10-26', '2026-10-27', '2026-10-28', '2026-10-29'], $source->asked);
    }

    public function testAFailureSurfacesWithTheWatermarkAndClearsOnRecovery(): void
    {
        $this->gsc($this->source())->fetch('2026-10-27');
        $broken = $this->source(static function (string $date): void {
            throw new GscException('KIP_E_GSC_AUTH: Google would not issue an access token.');
        });
        try {
            $this->gsc($broken)->fetch('2026-10-28');
            self::fail('expected a GscException');
        } catch (GscException $e) {
            self::assertStringContainsString('KIP_E_GSC_AUTH', $e->getMessage());
            self::assertStringContainsString('2026-10-28', $e->getMessage());
            self::assertStringContainsString('last good snapshot: 2026-10-27', $e->getMessage());
        }
        $status = $this->gsc($this->source())->status();
        self::assertSame('2026-10-27', $status['watermark']);
        self::assertSame('2026-10-28', $status['error']['date'] ?? null);
        self::assertSame(0, (int) $this->fx->pdo()->query("SELECT COUNT(*) FROM gsc_pages WHERE snapshot_date = '2026-10-28'")->fetchColumn());

        $this->gsc($this->source())->fetch('2026-10-28');
        self::assertNull($this->gsc($this->source())->status()['error']);
    }

    public function testABadDateIsRefused(): void
    {
        $this->expectException(GscException::class);
        $this->expectExceptionMessage('KIP_E_GSC_DATE');
        $this->gsc($this->source())->fetch('2026-13-45');
    }

    public function testMissingCredentialsFailLoudlyWithoutAnyRequest(): void
    {
        $transport = new class implements GscTransport {
            public int $calls = 0;

            public function post(string $url, array $headers, string $body): array
            {
                $this->calls++;
                return ['status' => 500, 'body' => ''];
            }
        };
        foreach (['', $this->fx->root . '/nope.json'] as $file) {
            try {
                (new GscApiSource($transport, $file, 'sc-domain:example.test'))->day('2026-10-28');
                self::fail('expected a GscException');
            } catch (GscException $e) {
                self::assertStringContainsString('KIP_E_GSC_CREDENTIALS', $e->getMessage());
            }
        }
        try {
            (new GscApiSource($transport, '/x.json', ''))->day('2026-10-28');
            self::fail('expected a GscException');
        } catch (GscException $e) {
            self::assertStringContainsString('KIP_E_GSC_SITE', $e->getMessage());
        }
        self::assertSame(0, $transport->calls);
    }

    public function testASignedAssertionIsExchangedAndRowsAreParsed(): void
    {
        if (!function_exists('openssl_pkey_new')) {
            self::markTestSkipped('ext-openssl is not available');
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $public = openssl_pkey_get_details($key)['key'];
        $file = $this->fx->root . '/key.json';
        file_put_contents($file, json_encode(['client_email' => 'svc@example.iam.test', 'private_key' => $pem]));

        $transport = new class implements GscTransport {
            /** @var list<array{url: string, headers: array<string, string>, body: string}> */
            public array $calls = [];

            public function post(string $url, array $headers, string $body): array
            {
                $this->calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
                if (str_contains($url, 'oauth2')) {
                    return ['status' => 200, 'body' => '{"access_token":"tok-123"}'];
                }
                $dim = json_decode($body, true)['dimensions'][0];
                $row = $dim === 'page'
                    ? ['keys' => ['https://example.test/blog/alpha'], 'clicks' => 4, 'impressions' => 40, 'ctr' => 0.1, 'position' => 2.5]
                    : ['keys' => ['kip cms'], 'clicks' => 2, 'impressions' => 20, 'ctr' => 0.1, 'position' => 3.5];
                return ['status' => 200, 'body' => json_encode(['rows' => [$row]])];
            }
        };
        $out = (new GscApiSource($transport, $file, 'sc-domain:example.test', static fn(): int => 1_793_361_600))->day('2026-10-28');

        self::assertSame('https://example.test/blog/alpha', $out['pages'][0]['url']);
        self::assertSame(4, $out['pages'][0]['clicks']);
        self::assertSame('kip cms', $out['queries'][0]['query']);

        parse_str($transport->calls[0]['body'], $form);
        self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type']);
        [$h, $c, $s] = explode('.', $form['assertion']);
        $dec = static fn(string $v): string => (string) base64_decode(strtr($v, '-_', '+/'));
        self::assertSame('RS256', json_decode($dec($h), true)['alg']);
        $claims = json_decode($dec($c), true);
        self::assertSame('svc@example.iam.test', $claims['iss']);
        self::assertSame(GscApiSource::SCOPE, $claims['scope']);
        self::assertSame(GscApiSource::TOKEN_URL, $claims['aud']);
        self::assertSame(1_793_361_600 + 3600, $claims['exp']);
        self::assertSame(1, openssl_verify("$h.$c", $dec($s), $public, OPENSSL_ALGO_SHA256));
        self::assertSame('Bearer tok-123', $transport->calls[1]['headers']['Authorization']);
        self::assertStringContainsString('sc-domain%3Aexample.test', $transport->calls[1]['url']);
        self::assertSame(['startDate' => '2026-10-28', 'endDate' => '2026-10-28'], array_intersect_key(json_decode($transport->calls[1]['body'], true), ['startDate' => 1, 'endDate' => 1]));
    }

    public function testARefusedTokenSurfacesGoogleSReason(): void
    {
        if (!function_exists('openssl_pkey_new')) {
            self::markTestSkipped('ext-openssl is not available');
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $file = $this->fx->root . '/key.json';
        file_put_contents($file, json_encode(['client_email' => 'svc@example.iam.test', 'private_key' => $pem]));
        $transport = new class implements GscTransport {
            public function post(string $url, array $headers, string $body): array
            {
                return ['status' => 400, 'body' => '{"error":"invalid_grant","error_description":"Invalid JWT Signature."}'];
            }
        };
        $this->expectException(GscException::class);
        $this->expectExceptionMessage('Invalid JWT Signature.');
        (new GscApiSource($transport, $file, 'sc-domain:example.test'))->day('2026-10-28');
    }

    private function seedForPanel(): void
    {
        $this->fx->seed();
        $this->fx->write('posts/2026-10-26-hostile.md', $this->fx->post('"<img src=x onerror=alert(1)>"', '2026-10-26T09:00:00Z', "slug: hostile\ncontent_creation_method: ai-assisted\nseries: s1\ntags: [seo]\n"));
        $this->fx->reindex();
        $pdo = $this->fx->pdo();
        $rows = [
            // [path, clicks per day in the latest window, clicks per day in the window before]
            ['/blog/alpha', 3, 1],      // +56 over 28 days
            ['/blog/beta', 1, 2],       // -28
            ['/about', 2, 2],           // no change: in neither list
            ['/blog/hostile', 5, 0],    // new, tagged seo, ai-assisted, series s1
            ['/blog/secret-draft', 9, 0], // a draft: never joined
            ['/blog/ghost', 9, 0],      // not in the index
        ];
        $ins = $pdo->prepare('INSERT INTO gsc_pages VALUES (?, ?, ?, ?, 0.1, 5.0)');
        foreach ($rows as [$path, $now, $before]) {
            for ($i = 0; $i < 28; $i++) {
                $ins->execute([gmdate('Y-m-d', strtotime('2026-10-28') - $i * 86400), $path, $now, $now * 10]);
                $ins->execute([gmdate('Y-m-d', strtotime('2026-10-28') - (28 + $i) * 86400), $path, $before, $before * 10]);
            }
        }
    }

    public function testMoversAndDeclinersAreComputedOverTwoWindows(): void
    {
        $this->seedForPanel();
        $r = (new Performance($this->fx->pdo()))->movers();

        self::assertSame('2026-10-28', $r['anchor']);
        self::assertSame(['/blog/hostile', '/blog/alpha'], array_column($r['movers'], 'url'));
        self::assertSame(['/blog/beta'], array_column($r['decliners'], 'url'));
        $alpha = $r['movers'][1];
        self::assertSame(84, (int) $alpha['clicks_now']);
        self::assertSame(28, (int) $alpha['clicks_before']);
        self::assertSame(56, (int) $alpha['delta']);
        self::assertEqualsWithDelta(5.0, (float) $alpha['position'], 0.001);
        self::assertSame(-28, (int) $r['decliners'][0]['delta']);
    }

    public function testFiltersNarrowByMethodSeriesAndTag(): void
    {
        $this->seedForPanel();
        $p = new Performance($this->fx->pdo());
        self::assertSame(['/blog/hostile'], array_column($p->movers(['method' => 'ai-assisted'])['movers'], 'url'));
        self::assertSame(['/blog/hostile'], array_column($p->movers(['series' => 's1'])['movers'], 'url'));
        self::assertSame([], $p->movers(['series' => 'nope'])['movers']);
        self::assertSame(['/blog/hostile', '/blog/alpha'], array_column($p->movers(['tag' => 'seo'])['movers'], 'url'));
        self::assertSame(['/blog/beta'], array_column($p->movers(['tag' => 'cms'])['decliners'], 'url'));
        self::assertSame(['ai-assisted'], $p->options()['methods']);
    }

    public function testAnEmptySnapshotTableGivesAnEmptyResult(): void
    {
        self::assertSame(['movers' => [], 'decliners' => [], 'anchor' => null], (new Performance($this->fx->pdo()))->movers());
    }

    public function testThePanelIs404ForAnonymousVisitorsAndEscapesWhatItShows(): void
    {
        $this->seedForPanel();
        self::assertSame(404, (new TestClient($this->fx->app()))->get('/admin/cms/performance')->status);

        $http = $this->admin($this->fx);
        $page = $http->get('/admin/cms/performance');
        self::assertSame(200, $page->status);
        self::assertStringNotContainsString('<img src=x', $page->body);
        self::assertStringContainsString('&lt;img src=x', $page->body);
        self::assertStringContainsString('cms:redirect /old-address /new-address --reason=kill-signal', $page->body);
        self::assertStringContainsString('No Search Console data', $page->body);

        // A filter value from the query string is escaped back into the form, not trusted.
        $hostile = $http->get('/admin/cms/performance', ['tag' => '"><script>alert(1)</script>']);
        self::assertStringNotContainsString('<script>alert(1)</script>', $hostile->body);
        self::assertStringContainsString('No pages gained clicks', $hostile->body);
    }

    public function testThePanelShowsTheStoredFailureAndTheWatermark(): void
    {
        $this->seedForPanel();
        $gsc = $this->gsc($this->source(static function (): void {
            throw new GscException('KIP_E_GSC_AUTH: <b>nope</b>');
        }));
        try {
            $gsc->fetch('2026-10-29');
        } catch (GscException) {
        }
        $this->fx->pdo()->exec("INSERT OR REPLACE INTO cms_meta VALUES ('gsc_watermark', '2026-10-28')");
        $body = $this->admin($this->fx)->get('/admin/cms/performance')->body;
        self::assertStringContainsString('The last import failed', $body);
        self::assertStringContainsString('KIP_E_GSC_AUTH', $body);
        self::assertStringNotContainsString('<b>nope</b>', $body);
        self::assertStringContainsString('Newest snapshot: 2026-10-28', $body);
    }

    public function testTheNightlyScheduleEntryExists(): void
    {
        $schedule = require dirname(__DIR__) . '/demo/app/schedule.php';
        self::assertIsArray($schedule);
        self::assertArrayHasKey('30 3 * * *', $schedule);
        self::assertIsCallable($schedule['30 3 * * *']);
    }
}
