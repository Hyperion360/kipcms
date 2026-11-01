<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class CliTest extends TestCase
{
    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return array{0: int, 1: string} */
    private function kip(string $cmd): array
    {
        $env = 'KIP_DATA_DIR=' . escapeshellarg($this->fx->data) . ' KIP_CONTENT_DIR=' . escapeshellarg($this->fx->content);
        exec($env . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/demo/bin/kip') . ' ' . $cmd . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    }

    private function cache(string $path): string
    {
        return (string) (new TestClient($this->fx->app()))->get($path)->headers['X-Kip-Cache'];
    }

    public function testReindexBuildsTheSiteAndPurgesTheCache(): void
    {
        [$code, $out] = $this->kip('cms:reindex');
        self::assertSame(0, $code, $out);
        self::assertSame('MISS', $this->cache('/blog/alpha'));
        self::assertSame('HIT', $this->cache('/blog/alpha'));

        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha CLI', '2026-10-27T09:00:00Z', "slug: alpha\n"), 1_700_000_700);
        [$code] = $this->kip('cms:reindex');
        self::assertSame(0, $code);
        self::assertSame('MISS', $this->cache('/blog/alpha'));
        self::assertStringContainsString('Alpha CLI', (new TestClient($this->fx->app()))->get('/blog/alpha')->body);
    }

    public function testTickCommandPicksUpEditsAndPurges(): void
    {
        $this->kip('cms:reindex');
        $this->cache('/blog/beta');
        self::assertSame('HIT', $this->cache('/blog/beta'));
        $this->fx->write('posts/2026-10-28-beta.md', $this->fx->post('Beta CLI', '2026-10-28T09:00:00Z', "slug: beta\n"), 1_700_000_800);
        [$code, $out] = $this->kip('cms:tick');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('purged', $out);
        self::assertSame('MISS', $this->cache('/blog/beta'));
    }

    public function testUnknownCommandIsAUsageError(): void
    {
        [$code, $out] = $this->kip('nope');
        self::assertSame(2, $code);
        self::assertStringContainsString('Usage', $out);
    }
}
