<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Document;
use Kip\Cms\Tick;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class TickTest extends TestCase
{
    private Fixture $fx;
    private int $now;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        // "Coming Later" is scheduled for 2026-12-01T09:00:00Z.
        $this->now = (int) strtotime('2026-11-01T12:00:00Z');
        $this->fx->clock = $this->now;
        $this->fx->reindex();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function tick(): Tick
    {
        return Tick::fromConfig($this->fx->config(), fn(): int => $this->now);
    }

    private function get(string $path, array $query = []): \Kip\Http\Response
    {
        return (new TestClient($this->fx->app()))->get($path, $query);
    }

    private function fileStatus(string $rel): string
    {
        return (string) Document::load($this->fx->content . '/' . $rel)->get('status');
    }

    public function testNothingDueMeansNothingFlips(): void
    {
        $r = $this->tick()->run();
        self::assertTrue($r->ran);
        self::assertSame([], $r->flipped);
        self::assertSame('scheduled', $this->fileStatus('posts/2026-12-01-later.md'));
        self::assertSame(404, $this->get('/blog/coming-later')->status);
    }

    public function testDuePostFlipsOnceInTheFileAndGoesLive(): void
    {
        $this->now = (int) strtotime('2026-12-01T09:00:00Z');
        $first = $this->tick()->run();
        self::assertSame(['posts/2026-12-01-later.md'], $first->flipped);
        self::assertSame('published', $this->fileStatus('posts/2026-12-01-later.md'));
        self::assertSame(200, $this->get('/blog/coming-later')->status);

        $second = $this->tick()->run();
        self::assertSame([], $second->flipped);
        self::assertFalse($second->purged);
    }

    public function testFlipKeepsFrontmatterOrderAndBody(): void
    {
        $this->now = (int) strtotime('2026-12-02T00:00:00Z');
        $before = file_get_contents($this->fx->content . '/posts/2026-12-01-later.md');
        $this->tick()->run();
        $after = file_get_contents($this->fx->content . '/posts/2026-12-01-later.md');
        self::assertSame(str_replace('status: scheduled', 'status: published', (string) $before), $after);
    }

    public function testLazyTickFlipsAndPurgesEvenWithAWarmPageCache(): void
    {
        $tick = $this->tick();
        $tick->run();
        $this->get('/');
        self::assertSame('HIT', (string) $this->get('/')->headers['X-Kip-Cache']);
        self::assertStringNotContainsString('Coming Later', $this->get('/')->body);

        $this->now = (int) strtotime('2026-12-01T09:00:30Z');
        // What public/index.php does: tick first, then handle().
        $r = $this->tick()->lazy();
        self::assertSame(['posts/2026-12-01-later.md'], $r->flipped);

        $home = $this->get('/');
        self::assertSame('MISS', (string) $home->headers['X-Kip-Cache']);
        self::assertStringContainsString('Coming Later', $home->body);
    }

    public function testLazyRunsOncePerMinute(): void
    {
        $tick = $this->tick();
        self::assertTrue($tick->lazy()->ran);
        $this->now += 30;
        self::assertFalse($this->tick()->lazy()->ran);
        $this->now += 60;
        self::assertTrue($this->tick()->lazy()->ran);
    }

    public function testHeldLockSkipsTheTick(): void
    {
        $lock = fopen($this->fx->content . '/.kip-tick.lock', 'c');
        self::assertNotFalse($lock);
        flock($lock, LOCK_EX);
        try {
            self::assertFalse($this->tick()->run()->ran);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        self::assertTrue($this->tick()->run()->ran);
    }

    public function testDriftScanPicksUpExternalEditsAndDeletes(): void
    {
        $this->tick()->run();
        $this->get('/blog/beta');
        $this->get('/about');
        self::assertSame('HIT', (string) $this->get('/blog/beta')->headers['X-Kip-Cache']);

        $this->fx->write('posts/2026-10-28-beta.md', $this->fx->post('Beta Edited', '2026-10-28T09:00:00Z', "slug: beta\ntags: [cms]\n"), 1_700_000_500);
        unlink($this->fx->content . '/pages/about.md');
        $this->now += 120;
        $r = $this->tick()->lazy();

        self::assertEqualsCanonicalizing(['posts/2026-10-28-beta.md', 'pages/about.md'], $r->drift);
        self::assertTrue($r->purged);
        self::assertStringContainsString('Beta Edited', $this->get('/blog/beta')->body);
        self::assertSame(404, $this->get('/about')->status);
    }

    public function testSameSecondDoubleEditIsNotMissed(): void
    {
        $abs = $this->fx->content . '/posts/2026-10-28-beta.md';
        $this->tick()->run();
        // Two edits inside one second, identical size, identical mtime, with
        // the clock sitting in that same second.
        $t = $this->now;
        $a = $this->fx->post('Beta One', '2026-10-28T09:00:00Z', "slug: beta\ntags: [cms]\n");
        $b = $this->fx->post('Beta Two', '2026-10-28T09:00:00Z', "slug: beta\ntags: [cms]\n");
        self::assertSame(strlen($a), strlen($b));
        $this->fx->write('posts/2026-10-28-beta.md', $a, $t);
        $this->tick()->run(); // indexes the first edit while the clock is still in that second
        self::assertStringContainsString('Beta One', $this->get('/blog/beta')->body);
        // second edit: same second, same size, same mtime
        file_put_contents($abs, $b);
        touch($abs, $t);
        $this->now = $t + 120;
        $this->tick()->run();
        self::assertStringContainsString('Beta Two', $this->get('/blog/beta')->body);
    }

    public function testSettingsEditIsNoticedByTheTick(): void
    {
        $this->tick()->run();
        $this->get('/search');
        self::assertSame('HIT', (string) $this->get('/search')->headers['X-Kip-Cache']);
        $this->fx->write('settings.json', json_encode(['name' => 'Fresh Name']), 1_700_000_900);
        $this->now += 120;
        $r = $this->tick()->lazy();
        self::assertTrue($r->settingsChanged);
        self::assertStringContainsString('Fresh Name', $this->get('/search')->body);
    }
}
