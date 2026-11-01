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

    public function testNewScaffoldsADraftThatLoadsAndIndexesAsADraft(): void
    {
        $this->cleanSite();
        [$code, $out] = $this->kip('cms:new post my-idea');
        self::assertSame(0, $code, $out);
        $rel = 'posts/' . gmdate('Y-m-d') . '-my-idea.md';
        self::assertStringContainsString($rel, $out);
        $doc = \Kip\Cms\Document::load($this->fx->content . '/' . $rel);
        self::assertSame('draft', $doc->meta['status']);
        self::assertSame('my-idea', $doc->meta['slug']);
        self::assertStringContainsString('stagger published_at', (string) file_get_contents($this->fx->content . '/' . $rel));
        [$code, $out] = $this->kip('cms:reindex');
        self::assertSame(0, $code, $out);
        self::assertStringNotContainsString('validation', $out);
        self::assertSame(404, (new TestClient($this->fx->app()))->get('/blog/my-idea')->status);

        [$code, $out] = $this->kip('cms:new post my-idea');
        self::assertSame(1, $code);
        self::assertStringContainsString('already exists', $out);
    }

    public function testNewDocsNeedsASectionAndRejectsBadInput(): void
    {
        $this->cleanSite();
        [$code] = $this->kip('cms:new docs setup');
        self::assertSame(2, $code);
        [$code] = $this->kip('cms:new post Bad_Slug');
        self::assertSame(2, $code);
        [$code] = $this->kip('cms:new page admin');
        self::assertSame(2, $code);
        [$code, $out] = $this->kip('cms:new docs setup --section=guide');
        self::assertSame(0, $code, $out);
        $doc = \Kip\Cms\Document::load($this->fx->content . '/docs/guide/setup.md');
        self::assertSame(['section' => 'guide', 'order' => 1], $doc->meta['docs']);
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

    /** @return array{0: int, 1: string} */
    private function kipWithStdin(string $cmd, string $stdin): array
    {
        $env = 'KIP_DATA_DIR=' . escapeshellarg($this->fx->data) . ' KIP_CONTENT_DIR=' . escapeshellarg($this->fx->content);
        $proc = proc_open($env . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/demo/bin/kip') . ' ' . $cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($proc);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($proc), $out];
    }

    public function testRedirectCommandStoresARedirectAndPurgesTheCache(): void
    {
        $this->kip('cms:reindex');
        self::assertSame('MISS', $this->cache('/about'));
        self::assertSame('HIT', $this->cache('/about'));
        [$code, $out] = $this->kip('cms:redirect /old-about /blog/alpha');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('/old-about -> /blog/alpha (301)', $out);
        $r = (new TestClient($this->fx->app()))->get('/old-about');
        self::assertSame(301, $r->status);
        self::assertSame('/blog/alpha', $r->headers['Location']);
        self::assertSame('MISS', $this->cache('/about'), 'the cache was purged');
    }

    public function testRedirectCommandWarnsWhenTheOldAddressIsALivePage(): void
    {
        $this->kip('cms:reindex');
        [$code, $out] = $this->kip('cms:redirect /about /blog/alpha');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('is a live page', $out);
    }

    public function testRedirectCommandTakesAStatusAndRefusesLoopsAndBadPaths(): void
    {
        $this->kip('cms:reindex');
        [$code] = $this->kip('cms:redirect /promo /about --status=302 --reason=campaign');
        self::assertSame(0, $code);
        self::assertSame(302, (new TestClient($this->fx->app()))->get('/promo')->status);
        [$code, $out] = $this->kip('cms:redirect /about /about');
        self::assertSame(1, $code);
        self::assertStringContainsString('itself', $out);
        [$code, $out] = $this->kip('cms:redirect https://evil.test /about');
        self::assertSame(1, $code);
        self::assertStringContainsString('not a site path', $out);
        [$code, $out] = $this->kip('cms:redirect /a /b --status=200');
        self::assertSame(1, $code);
        [$code, $out] = $this->kip('cms:redirect /only-one');
        self::assertSame(2, $code);
        self::assertStringContainsString('Usage', $out);
    }

    public function testRedirectCommandWarnsWhenTheRouterCanNeverDeliverTheOldAddress(): void
    {
        $this->kip('cms:reindex');
        [$code, $out] = $this->kip('cms:redirect /old-page.html /about');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('will never fire', $out);
        [$code, $out] = $this->kip('cms:redirect /old_page /about');
        self::assertStringNotContainsString('never fire', $out);
        [, $out] = $this->kipWithStdin('cms:redirect --stdin', "/Old/Page\t/about\n");
        self::assertStringContainsString('will never fire', $out);
    }

    public function testRedirectCommandBulkReadsLinesFromStdin(): void
    {
        $this->kip('cms:reindex');
        [$code, $out] = $this->kipWithStdin('cms:redirect --stdin', "/one\t/about\n/two\t/blog/alpha\n");
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Added or changed 2', $out);
        self::assertSame(301, (new TestClient($this->fx->app()))->get('/one')->status);
        self::assertSame(301, (new TestClient($this->fx->app()))->get('/two')->status);
        [$code, $out] = $this->kipWithStdin('cms:redirect --stdin', "/three\t/about\ngarbage\n");
        self::assertSame(1, $code, 'a bad line is a failure exit');
        self::assertStringContainsString('line 2', $out);
        self::assertSame(301, (new TestClient($this->fx->app()))->get('/three')->status, 'the good line still applied');
    }

    public function testUnknownCommandIsAUsageError(): void
    {
        [$code, $out] = $this->kip('nope');
        self::assertSame(2, $code);
        self::assertStringContainsString('Usage', $out);
    }

    public function testTickReportsABrokenFileOnStderrAndExitsOne(): void
    {
        $this->kip('cms:reindex');
        $this->fx->write('posts/2026-11-01-broken.md', "---\ntitle: [oops\n---\nbody\n", 1_700_000_900);
        [$code, $out] = $this->kip('cms:tick');
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('posts/2026-11-01-broken.md: KIP_E_FRONTMATTER_SYNTAX', $out);
        self::assertStringContainsString('Flipped 0 scheduled', $out);
    }

    public function testValidatePrintsProblemsAndExitsOne(): void
    {
        $this->cleanSite();
        $this->fx->write('posts/2026-10-31-thin.md', "---\ntitle: Thin\nstatus: published\npublished_at: 2026-10-31T09:00:00Z\nauthor: danilo\n---\nNo summary here.\n");
        [$code, $out] = $this->kip('cms:validate');
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('1 validation problem:', $out);
        self::assertMatchesRegularExpression('#posts/2026-10-31-thin\.md(:\d+)? KIP_E_\w+ summary:#', $out);
    }

    public function testValidateOfACleanTreeExitsZero(): void
    {
        $this->cleanSite();
        [$code, $out] = $this->kip('cms:validate');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('No validation problems.', $out);
    }

    public function testValidateNotesATargetSearchConsoleHasNeverReported(): void
    {
        $this->cleanSite();
        $this->fx->write('posts/2026-10-30-targeted.md', $this->fx->post('Targeted', '2026-10-30T09:00:00Z', "search_term_targets: [never seen]\n"));
        $this->kip('cms:reindex');
        $pdo = $this->fx->pdo();
        $pdo->exec("INSERT INTO gsc_queries (snapshot_date, query, clicks, impressions, position) VALUES ('2026-10-31', 'something else', 1, 2, 3.0)");
        [$code, $out] = $this->kip('cms:validate');
        self::assertSame(0, $code, 'a note never fails the check: ' . $out);
        self::assertStringContainsString('No validation problems.', $out);
        self::assertStringContainsString("Note: /blog/targeted targets the search term 'never seen'", $out);
    }

    public function testSitemapCommandCountsUrlsAndClearsTheCachedSitemap(): void
    {
        $this->fx->write('settings.json', '{"name":"S","base_url":"https://example.test"}');
        $this->kip('cms:reindex');
        $this->cache('/sitemap.xml');
        self::assertSame('HIT', $this->cache('/sitemap.xml'));
        [$code, $out] = $this->kip('cms:sitemap');
        self::assertSame(0, $code, $out);
        self::assertMatchesRegularExpression('/Sitemap lists \d+ URLs/', $out);
        $live = (new TestClient($this->fx->app()))->get('/sitemap.xml');
        self::assertSame(substr_count($live->body, '<loc>'), (int) preg_replace('/\D+(\d+) URLs.*/s', '$1', $out));
        self::assertSame('MISS', (string) $live->headers['X-Kip-Cache']);
    }

    public function testTheEveryMinuteScheduleEntryRunsTheTickAndThrowsOnABrokenFile(): void
    {
        $this->kip('cms:reindex');
        $run = function (): array {
            $env = 'KIP_DATA_DIR=' . escapeshellarg($this->fx->data) . ' KIP_CONTENT_DIR=' . escapeshellarg($this->fx->content);
            $code = '$s = require ' . var_export(dirname(__DIR__) . '/demo/app/schedule.php', true) . '; try { $s["* * * * *"](); echo "ok"; } catch (Throwable $e) { echo "threw: " . $e->getMessage(); }';
            exec($env . ' ' . escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg('require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';' . $code) . ' 2>&1', $out);
            return $out;
        };
        self::assertSame(['ok'], $run());
        $this->fx->write('posts/2026-11-01-broken.md', "---\ntitle: [oops\n---\nbody\n", 1_700_000_900);
        $out = implode("\n", $run());
        self::assertStringContainsString('threw: tick skipped: posts/2026-11-01-broken.md: KIP_E_FRONTMATTER_SYNTAX', $out);
    }
}
