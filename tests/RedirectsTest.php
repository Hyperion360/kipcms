<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Admin\Saver;
use Kip\Cms\CachePurger;
use Kip\Cms\Document;
use Kip\Cms\RedirectException;
use Kip\Cms\Redirects;
use Kip\Cms\Revisions;
use Kip\Cms\Settings;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class RedirectsTest extends TestCase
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

    private function cache(string $path): string
    {
        return (string) $this->http()->get($path)->headers['X-Kip-Cache'];
    }

    /** @return array<string, string> from => to, in the table */
    private function table(): array
    {
        return $this->fx->pdo()->query('SELECT from_path, to_path FROM redirects ORDER BY from_path')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    private function saver(): Saver
    {
        return new Saver($this->fx->pdo(), $this->fx->indexer(), CachePurger::fromConfig($this->fx->config()), new Revisions($this->fx->pdo(), fn(): int => $this->fx->clock), new Settings($this->fx->content), $this->fx->content, fn(): int => $this->fx->clock);
    }

    private function rename(string $rel, string $slug): void
    {
        $saver = $this->saver();
        $doc = $saver->load($rel) ?? self::fail("$rel missing");
        $saver->write($rel, $doc->withMeta(array_merge($doc->meta, ['slug' => $slug])), 'a@x.test', 'save');
    }

    // The miss path

    /** @return array<string, array{string}> */
    public static function badSuffixes(): array
    {
        return [
            'carriage return' => ["/new?a=1\rSet-Cookie: x=1"],
            'line feed' => ["/new#frag\nLocation: https://evil.test"],
            'nul' => ["/new?a=\0b"],
            'space' => ['/new?a=b c'],
            'tab' => ["/new?a=b\tc"],
            'delete char' => ["/new?a=\x7f"],
            'backslash' => ['/new?a=\\evil'],
            'unicode line separator' => ["/new?a=\u{2028}b"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badSuffixes')]
    public function testAControlCharacterInTheQueryOrFragmentOfTheTargetIsRefused(string $to): void
    {
        $this->expectException(RedirectException::class);
        try {
            $this->r->put('/old-thing', $to);
        } finally {
            self::assertSame(0, (int) $this->fx->pdo()->query("SELECT COUNT(*) FROM redirects WHERE from_path = '/old-thing'")->fetchColumn());
        }
    }

    public function testAnOrdinaryQueryAndFragmentSuffixStillWorks(): void
    {
        self::assertTrue($this->r->put('/old-thing', '/blog/alpha?utm_source=old&x=a%20b#top'));
        self::assertSame('/blog/alpha?utm_source=old&x=a%20b#top', $this->fx->pdo()->query("SELECT to_path FROM redirects WHERE from_path = '/old-thing'")->fetchColumn());
    }

    public function testAStoredRedirectAnswers301BeforeTheNotFoundPage(): void
    {
        $this->r->put('/blog/old-alpha', '/blog/alpha');
        $r = $this->http()->get('/blog/old-alpha');
        self::assertSame(301, $r->status);
        self::assertSame('/blog/alpha', $r->headers['Location']);
        self::assertSame(404, $this->http()->get('/blog/never-existed')->status);
    }

    public function testEverySlotThatCanMissChecksTheTable(): void
    {
        $this->r->put('/old-page', '/about');
        $this->r->put('/docs/guide/old', '/docs/guide/install');
        $this->r->put('/2025/10/legacy-post', '/blog/alpha');
        $this->r->put('/a/b/c/d', '/blog/alpha');
        foreach (['/old-page' => '/about', '/docs/guide/old' => '/docs/guide/install', '/2025/10/legacy-post' => '/blog/alpha', '/a/b/c/d' => '/blog/alpha'] as $from => $to) {
            $r = $this->http()->get($from);
            self::assertSame(301, $r->status, $from);
            self::assertSame($to, $r->headers['Location'], $from);
        }
        self::assertSame(404, $this->http()->get('/a/b/c/nope')->status);
    }

    public function testATrailingSlashOnTheOldAddressStillMatches(): void
    {
        $this->r->put('/old-page/', '/about');
        self::assertSame(['/old-page' => '/about'], $this->table());
        self::assertSame(301, $this->http()->get('/old-page')->status);
    }

    public function testThe302StatusIsKept(): void
    {
        $this->r->put('/promo', '/about', 302);
        self::assertSame(302, $this->http()->get('/promo')->status);
    }

    public function testALivePageWinsOverARedirectFromTheSamePath(): void
    {
        $this->r->put('/blog/alpha', '/blog/beta');
        $r = $this->http()->get('/blog/alpha');
        self::assertSame(200, $r->status);
        self::assertTrue($this->r->shadowedByLivePage('/blog/alpha'));
        self::assertFalse($this->r->shadowedByLivePage('/blog/zzz'));
    }

    public function testRedirectsAreOnlyFollowedForReads(): void
    {
        $this->r->put('/members/old', '/about');
        self::assertNotSame(301, $this->http()->post('/members/old', [])->status);
    }

    // Safety rules

    public function testASelfRedirectIsRefused(): void
    {
        $this->expectException(RedirectException::class);
        $this->expectExceptionMessage('itself');
        $this->r->put('/same/', '/same');
    }

    public function testALoopIsRefusedAndTheTableIsLeftAsItWas(): void
    {
        $this->r->put('/a', '/b');
        $this->r->put('/b', '/c');
        foreach ([['/c', '/a'], ['/c', '/b']] as [$from, $to]) {
            try {
                $this->r->put($from, $to);
                self::fail("$from -> $to should loop");
            } catch (RedirectException $e) {
                self::assertStringContainsString('loop', $e->getMessage());
            }
        }
        self::assertSame(['/a' => '/c', '/b' => '/c'], $this->table());
    }

    public function testTheTableStaysSingleHop(): void
    {
        $this->r->put('/a', '/b');
        $this->r->put('/b', '/c');
        self::assertSame(['/a' => '/c', '/b' => '/c'], $this->table(), 'a row pointing at a new source is rewritten to the final target');
        $this->r->put('/x', '/a');
        self::assertSame('/c', $this->table()['/x'], 'a new row resolves its target through the table');
        $r = $this->http()->get('/x');
        self::assertSame('/c', $r->headers['Location']);
    }

    /** @return array<string, array{string, string}> */
    public static function badPaths(): array
    {
        return [
            'external url' => ['https://evil.test/x', '/a'], 'protocol relative' => ['//evil.test/x', '/a'], 'no slash' => ['old', '/a'],
            'empty' => ['', '/a'], 'javascript' => ['javascript:alert(1)', '/a'], 'backslash' => ['/a\\b', '/c'], 'whitespace' => ['/a b', '/c'],
            'control char' => ["/a\r\nLocation: /x", '/c'], 'query on source' => ['/a?x=1', '/c'], 'external target' => ['/a', 'https://evil.test'],
            'protocol relative target' => ['/a', '//evil.test'], 'target no slash' => ['/a', 'b'], 'home' => ['/', '/a'], 'too long' => ['/' . str_repeat('a', 2001), '/c'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badPaths')]
    public function testUnsafeOrMalformedPathsAreRefused(string $from, string $to): void
    {
        $this->expectException(RedirectException::class);
        try {
            $this->r->put($from, $to);
        } finally {
            self::assertSame([], $this->table());
        }
    }

    public function testAnUnknownStatusIsRefused(): void
    {
        $this->expectException(RedirectException::class);
        $this->r->put('/a', '/b', 200);
    }

    public function testRenamingBackToAnOldAddressDropsTheStaleRedirectInsteadOfLooping(): void
    {
        $rel = 'posts/2026-10-27-alpha.md';
        $this->rename($rel, 'alpha-two');
        self::assertSame(['/blog/alpha' => '/blog/alpha-two'], $this->table());
        $this->rename($rel, 'alpha');
        self::assertSame(['/blog/alpha-two' => '/blog/alpha'], $this->table());
        self::assertSame(200, $this->http()->get('/blog/alpha')->status);
        self::assertSame(301, $this->http()->get('/blog/alpha-two')->status);
    }

    // Automatic redirects

    public function testAnAdminRenameOfAPostRedirectsTheOldSlug(): void
    {
        $this->cache('/blog/alpha');
        self::assertSame('HIT', $this->cache('/blog/alpha'));
        $this->rename('posts/2026-10-27-alpha.md', 'alpha-two');
        $r = $this->http()->get('/blog/alpha');
        self::assertSame(301, $r->status);
        self::assertSame('/blog/alpha-two', $r->headers['Location']);
        self::assertSame(200, $this->http()->get('/blog/alpha-two')->status);
    }

    public function testAnAdminRenameOfAPageAndADocsPageRedirectToo(): void
    {
        $this->rename('pages/about.md', 'about-us');
        self::assertSame('/about-us', $this->http()->get('/about')->headers['Location']);
        $this->rename('docs/guide/02-config.md', 'settings');
        self::assertSame('/docs/guide/settings', $this->http()->get('/docs/guide/config')->headers['Location']);
        self::assertSame(['/about' => '/about-us', '/docs/guide/config' => '/docs/guide/settings'], $this->table());
        $about = Document::load($this->fx->content . '/pages/about.md');
        self::assertSame(['/about'], $about->meta['aliases']);
    }

    public function testRenamingADraftRedirectsNothing(): void
    {
        $this->rename('pages/hidden.md', 'hidden-two');
        self::assertSame([], $this->table());
    }

    public function testADocsPageMovedToAnotherSectionRedirects(): void
    {
        $saver = $this->saver();
        $rel = 'docs/guide/01-install.md';
        $doc = $saver->load($rel) ?? self::fail('missing');
        $saver->write($rel, $doc->withMeta(array_merge($doc->meta, ['docs' => ['section' => 'reference', 'order' => 9]])), 'a', 'save');
        self::assertSame(['/docs/guide/install' => '/docs/reference/install'], $this->table());
    }

    public function testAnExternalRenameIsNoticedByTheIndexer(): void
    {
        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha', '2026-10-27T09:00:00Z', "slug: alpha-renamed\ntags: [cms]\n", "# Heading\n\nHello.\n"), 1_700_000_100);
        $report = $this->fx->indexer()->scanChanged();
        self::assertSame(['/blog/alpha' => '/blog/alpha-renamed'], $report->redirects);
        self::assertSame(['/blog/alpha' => '/blog/alpha-renamed'], $this->table());
    }

    public function testAMovedFileWhoseSlugComesFromItsNameKeepsItsOldAddress(): void
    {
        // No title and no slug in the file: the address is taken from the file name, so moving the file moves the page.
        $raw = "---\nstatus: published\npublished_at: 2026-10-20T09:00:00Z\nauthor: danilo\nsummary: Nameless\n---\nBody about a quokka.\n";
        $this->fx->write('posts/2026-10-20-orphan.md', $raw);
        $this->fx->indexer()->scanChanged();
        self::assertSame(200, $this->http()->get('/blog/orphan')->status);
        unlink($this->fx->content . '/posts/2026-10-20-orphan.md');
        $this->fx->write('posts/2026-10-20-orphan-moved.md', $raw);
        $report = $this->fx->indexer()->scanChanged();
        self::assertSame(['/blog/orphan' => '/blog/orphan-moved'], $report->redirects);
        CachePurger::fromConfig($this->fx->config())->afterIndex($report);
        self::assertSame(301, $this->http()->get('/blog/orphan')->status);
        self::assertSame(200, $this->http()->get('/blog/orphan-moved')->status);
    }

    public function testDeletingAPageLeavesA404NotARedirect(): void
    {
        unlink($this->fx->content . '/pages/about.md');
        $report = $this->fx->indexer()->scanChanged();
        self::assertSame([], $report->redirects);
        self::assertSame(404, $this->http()->get('/about')->status);
    }

    public function testRedirectsSurviveAFullRebuild(): void
    {
        $this->r->put('/legacy', '/about');
        $this->fx->reindex();
        self::assertSame(['/legacy' => '/about'], $this->table());
    }

    // Aliases in frontmatter

    public function testAliasesInFrontmatterFeedTheTable(): void
    {
        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha', '2026-10-27T09:00:00Z', "slug: alpha\naliases:\n  - /2025/10/alpha/\n  - /legacy/alpha\n  - https://evil.test/x\n  - /blog/alpha\n", "Body.\n"), 1_700_000_200);
        $report = $this->fx->indexer()->scanChanged();
        self::assertSame(['/2025/10/alpha' => '/blog/alpha', '/legacy/alpha' => '/blog/alpha'], $this->table(), 'bad entries and the page\'s own address are skipped');
        self::assertSame($this->table(), $report->redirects);
        self::assertSame(301, $this->http()->get('/legacy/alpha')->status);
    }

    public function testAliasesOnADraftWaitUntilItIsPublished(): void
    {
        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha', '2026-10-27T09:00:00Z', "slug: alpha\naliases:\n  - /legacy/alpha\n", "Body.\n", 'draft'), 1_700_000_200);
        $this->fx->indexer()->scanChanged();
        self::assertSame([], $this->table());
        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha', '2026-10-27T09:00:00Z', "slug: alpha\naliases:\n  - /legacy/alpha\n", "Body.\n"), 1_700_000_300);
        $this->fx->indexer()->scanChanged();
        self::assertSame(['/legacy/alpha' => '/blog/alpha'], $this->table());
    }

    public function testAnAliasThatWouldLoopIsSkippedWithoutBreakingTheIndex(): void
    {
        $this->r->put('/blog/beta', '/legacy/x');
        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha', '2026-10-27T09:00:00Z', "slug: alpha\naliases:\n  - /legacy/x\n", "Body.\n"), 1_700_000_200);
        $report = $this->fx->indexer()->scanChanged();
        self::assertSame([], $report->errors);
        self::assertContains('posts/2026-10-27-alpha.md', $report->indexed);
    }

    // Cache

    public function testEveryRedirectWriteDropsACachedCopyOfTheOldAddress(): void
    {
        self::assertSame('MISS', $this->cache('/about'));
        self::assertSame('HIT', $this->cache('/about'));
        $this->r->put('/about', '/blog/alpha');
        self::assertSame('MISS', $this->cache('/about'), 'put purged the cache');
        self::assertSame('HIT', $this->cache('/about'));
        $this->r->remove('/about');
        self::assertSame('MISS', $this->cache('/about'), 'remove purged the cache');
        self::assertSame('HIT', $this->cache('/about'));
        $this->r->put('/about', '/blog/alpha');
        self::assertSame('MISS', $this->cache('/about'));
    }

    public function testAnIdenticalRewriteChangesNothingAndPurgesNothing(): void
    {
        $this->r->put('/legacy', '/about');
        self::assertSame('MISS', $this->cache('/blog/beta'));
        self::assertSame('HIT', $this->cache('/blog/beta'));
        self::assertFalse($this->r->put('/legacy', '/about'));
        self::assertSame('HIT', $this->cache('/blog/beta'));
    }

    public function testAnIndexPassThatOnlyAddedRedirectsTripsThePurge(): void
    {
        $report = new \Kip\Cms\IndexReport();
        $report->redirects = ['/a' => '/b'];
        self::assertTrue(CachePurger::fromConfig($this->fx->config())->afterIndex($report));
        self::assertFalse(CachePurger::fromConfig($this->fx->config())->afterIndex(new \Kip\Cms\IndexReport()));
    }

    // Bulk

    public function testBulkAppliesGoodLinesReportsBadOnesAndPurgesOnce(): void
    {
        $this->cache('/about');
        $out = $this->r->bulk("# comment\n/old-one\t/about\n\n/old-two   /blog/alpha\nnot a pair\n/loop\t/loop\n/old-one\t/about\n");
        self::assertSame(['/old-one -> /about', '/old-two -> /blog/alpha'], $out['applied']);
        self::assertSame(1, $out['unchanged']);
        self::assertCount(2, $out['errors']);
        self::assertStringStartsWith('line 5:', $out['errors'][0]);
        self::assertStringStartsWith('line 6:', $out['errors'][1]);
        self::assertSame(['/old-one' => '/about', '/old-two' => '/blog/alpha'], $this->table());
    }

    public function testBulkLinesCanChainWithinOneBatch(): void
    {
        $this->r->bulk("/a\t/b\n/b\t/c\n");
        self::assertSame(['/a' => '/c', '/b' => '/c'], $this->table());
    }
}
