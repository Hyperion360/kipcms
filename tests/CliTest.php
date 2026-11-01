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

    /** A tree that passes the publish gate: one author, one complete post. */
    private function cleanSite(): void
    {
        $this->fx->cleanup();
        $this->fx = new Fixture();
        $this->fx->write('authors/danilo.md', "---\nname: Danilo\n---\nAbout.\n");
        $this->fx->write('posts/2026-10-27-good.md', $this->fx->post('Good', '2026-10-27T09:00:00Z'));
    }

    public function testReindexPrintsValidatorHintsWithFileLineAndCodeButStillExitsZero(): void
    {
        $this->cleanSite();
        $this->fx->write('posts/2026-10-31-thin.md', "---\ntitle: Thin\nstatus: published\npublished_at: 2026-10-31T09:00:00Z\nauthor: danilo\n---\nNo summary here.\n");
        [$code, $out] = $this->kip('cms:reindex');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('1 validation problem:', $out);
        self::assertMatchesRegularExpression('#posts/2026-10-31-thin\.md(:\d+)? KIP_E_\w+ summary:#', $out);
        self::assertStringContainsString('(hint:', $out);
        self::assertStringNotContainsString('2026-10-27-good.md', $out);
    }

    public function testReindexOfACleanTreePrintsNoValidationWarnings(): void
    {
        $this->cleanSite();
        [$code, $out] = $this->kip('cms:reindex');
        self::assertSame(0, $code, $out);
        self::assertStringNotContainsString('validation', $out);
    }

    public function testValidateAfterReindexResolvesAuthorsAndIsLenientWithDrafts(): void
    {
        $this->cleanSite();
        $this->fx->write('posts/2026-10-31-wip.md', "---\ntitle: WIP\n---\nDraft.\n");
        $m = \Kip\Cms\Maintenance::fromConfig($this->fx->config(false));
        $m->reindex();
        self::assertSame([], $m->validate(new \DateTimeImmutable('2026-11-01T00:00:00Z'))->collected());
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
