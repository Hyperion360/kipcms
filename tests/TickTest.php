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
        $this->get('/robots.txt');
        self::assertSame('HIT', (string) $this->get('/robots.txt')->headers['X-Kip-Cache']);
        $this->fx->write('settings.json', json_encode(['name' => 'Fresh Name']), 1_700_000_900);
        $this->now += 120;
        $r = $this->tick()->lazy();
        self::assertTrue($r->settingsChanged);
        self::assertSame('MISS', (string) $this->get('/robots.txt')->headers['X-Kip-Cache'], 'the settings change purged the cache');
        self::assertStringContainsString('Fresh Name', $this->get('/about')->body);
    }

    public function testOneBrokenScheduledFileDoesNotWedgeTheTick(): void
    {
        $this->fx->write('posts/2026-12-01-early.md', $this->fx->post('Early', '2026-12-01T08:00:00Z', "slug: early\n", "Soon.\n", 'scheduled'), 1_700_000_100);
        $this->fx->reindex();
        $this->fx->write('posts/2026-12-01-early.md', "---\ntitle: [oops\n---\nbody\n", 1_700_000_200);
        $this->now = (int) strtotime('2026-12-02T00:00:00Z');

        $r = $this->tick()->run();
        self::assertTrue($r->ran);
        self::assertSame(['posts/2026-12-01-later.md'], $r->flipped, 'the healthy file still publishes');
        self::assertArrayHasKey('posts/2026-12-01-early.md', $r->errors);
        self::assertStringContainsString('KIP_E_FRONTMATTER_SYNTAX', $r->errors['posts/2026-12-01-early.md']);
        // The old row is kept: still scheduled, retried and reported again next tick.
        $status = $this->fx->pdo()->query("SELECT status FROM content_index WHERE path = 'posts/2026-12-01-early.md'")->fetchColumn();
        self::assertSame('scheduled', $status);
        $again = $this->tick()->run();
        self::assertArrayHasKey('posts/2026-12-01-early.md', $again->errors);
    }

    public function testANewBrokenFileIsReportedNotThrown(): void
    {
        $this->fx->write('posts/2026-11-01-broken.md', "---\ntitle: [oops\n---\nbody\n", 1_700_000_300);
        $r = $this->tick()->run();
        self::assertSame(['posts/2026-11-01-broken.md'], array_keys($r->errors));
    }

    public function testFlipLeavesAPublishRevisionOfTheScheduledText(): void
    {
        $rel = 'posts/2026-12-01-later.md';
        $before = (string) file_get_contents($this->fx->content . '/' . $rel);
        $this->now = (int) strtotime('2026-12-01T09:00:00Z');
        $this->tick()->run();
        $rows = $this->fx->pdo()->query("SELECT reason, body FROM revisions WHERE path = '$rel'")->fetchAll();
        self::assertCount(1, $rows);
        self::assertSame('publish', $rows[0]['reason']);
        self::assertSame($before, $rows[0]['body']);
    }

    public function testFlipWaitsForTheSaveLock(): void
    {
        $this->now = (int) strtotime('2026-12-01T09:00:00Z');
        $cfg = $this->fx->root . '/config.json';
        file_put_contents($cfg, json_encode(['db' => $this->fx->config()['db'], 'content_dir' => $this->fx->content, 'data_dir' => $this->fx->data, 'cache_db' => $this->fx->config()['cache_db']]));
        $lock = fopen($this->fx->content . '/.kip-save.lock', 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        $cmd = [PHP_BINARY, __DIR__ . '/fixtures/tick_worker.php', dirname(__DIR__) . '/vendor/autoload.php', $cfg, (string) $this->now];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        usleep(1_500_000);
        self::assertTrue(proc_get_status($proc)['running'], 'the flip must wait while a save holds the lock');
        self::assertSame('scheduled', $this->fileStatus('posts/2026-12-01-later.md'));
        flock($lock, LOCK_UN);
        fclose($lock);
        $out = stream_get_contents($pipes[1]);
        proc_close($proc);
        self::assertSame('["posts\/2026-12-01-later.md"]', $out);
        self::assertSame('published', $this->fileStatus('posts/2026-12-01-later.md'));
    }

    public function testASaveThatLandsFirstWinsOverTheFlip(): void
    {
        // The index still says scheduled, but the file was changed back to a draft by a save.
        $rel = 'posts/2026-12-01-later.md';
        $abs = $this->fx->content . '/' . $rel;
        file_put_contents($abs, str_replace('status: scheduled', 'status: draft', (string) file_get_contents($abs)));
        $this->now = (int) strtotime('2026-12-02T00:00:00Z');
        $r = $this->tick()->run();
        self::assertNotContains($rel, $r->flipped);
        self::assertSame('draft', $this->fileStatus($rel));
    }
}
