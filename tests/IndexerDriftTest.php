<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Redirects;
use Kip\Cms\Tick;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** Files edited, deleted or moved outside the admin: the index has to catch up the same way. */
final class IndexerDriftTest extends TestCase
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

    /** @return list<string> */
    private function indexedPaths(string $like): array
    {
        $st = $this->fx->pdo()->prepare('SELECT path FROM content_index WHERE path LIKE ? ORDER BY path');
        $st->execute([$like]);
        /** @var list<string> */
        return $st->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function twoWithOneSlug(): void
    {
        $this->fx->write('posts/2026-10-01-a.md', $this->fx->post('First', '2026-10-01T09:00:00Z', "slug: dup\n"));
        $this->fx->write('posts/2026-10-02-b.md', $this->fx->post('Second', '2026-10-02T09:00:00Z', "slug: dup\n"));
        $this->fx->reindex();
        self::assertSame(['posts/2026-10-01-a.md'], $this->indexedPaths('posts/2026-10-0%'));
    }

    public function testDeletingTheWinnerPromotesTheLoserAtOnce(): void
    {
        $this->twoWithOneSlug();
        unlink($this->fx->content . '/posts/2026-10-01-a.md');
        $report = $this->fx->indexer()->indexFile('posts/2026-10-01-a.md');
        self::assertSame(['posts/2026-10-02-b.md'], $this->indexedPaths('posts/2026-10-0%'));
        self::assertContains('posts/2026-10-02-b.md', $report->indexed);
        self::assertSame([], $this->fx->indexer()->storedCollisions());
    }

    public function testTheWinnerMovingToAnotherSlugPromotesTheLoser(): void
    {
        $this->twoWithOneSlug();
        $this->fx->write('posts/2026-10-01-a.md', $this->fx->post('First', '2026-10-01T09:00:00Z', "slug: elsewhere\n"), 1_700_000_100);
        $this->fx->indexer()->indexFile('posts/2026-10-01-a.md');
        self::assertSame(['posts/2026-10-01-a.md', 'posts/2026-10-02-b.md'], $this->indexedPaths('posts/2026-10-0%'));
        self::assertSame([], $this->fx->indexer()->storedCollisions());
    }

    public function testAWinnerThatKeepsItsSlugKeepsTheLoserOut(): void
    {
        $this->twoWithOneSlug();
        $this->fx->write('posts/2026-10-01-a.md', $this->fx->post('First Again', '2026-10-01T09:00:00Z', "slug: dup\n"), 1_700_000_100);
        $this->fx->indexer()->indexFile('posts/2026-10-01-a.md');
        self::assertSame(['posts/2026-10-01-a.md'], $this->indexedPaths('posts/2026-10-0%'));
        self::assertSame(['posts/2026-10-02-b.md' => 'posts/2026-10-01-a.md'], $this->fx->indexer()->storedCollisions());
    }

    public function testAMoveThatAlsoChangesTheSlugRedirectsWhenTheFilesShareAnId(): void
    {
        $this->fx->write('posts/2026-10-01-old.md', $this->fx->post('Old', '2026-10-01T09:00:00Z', "slug: old-slug\nid: doc-7\n", "The first body.\n"));
        $this->fx->reindex();
        unlink($this->fx->content . '/posts/2026-10-01-old.md');
        $this->fx->write('posts/2026-10-05-new.md', $this->fx->post('New', '2026-10-05T09:00:00Z', "slug: new-slug\nid: doc-7\n", "A rewritten body.\n"), 1_700_000_100);
        $report = $this->fx->indexer()->scanChanged();
        self::assertSame(['/blog/old-slug' => '/blog/new-slug'], $report->redirects);
        self::assertSame('/blog/new-slug', (new Redirects($this->fx->pdo()))->lookup('/blog/old-slug')['to'] ?? null);
    }

    public function testAnIdThatTwoVanishedFilesShareMakesNoGuess(): void
    {
        $this->fx->write('posts/2026-10-01-one.md', $this->fx->post('One', '2026-10-01T09:00:00Z', "slug: one\nid: same\n", "Body one.\n"));
        $this->fx->write('posts/2026-10-02-two.md', $this->fx->post('Two', '2026-10-02T09:00:00Z', "slug: two\nid: same\n", "Body two.\n"));
        $this->fx->reindex();
        unlink($this->fx->content . '/posts/2026-10-01-one.md');
        unlink($this->fx->content . '/posts/2026-10-02-two.md');
        $this->fx->write('posts/2026-10-09-merged.md', $this->fx->post('Merged', '2026-10-09T09:00:00Z', "slug: merged\nid: same\n", "Body merged.\n"), 1_700_000_100);
        self::assertSame([], $this->fx->indexer()->scanChanged()->redirects);
    }

    public function testAMoveThatChangesTheSlugAndKeepsTheBodyRedirectsWhenNothingElseMatches(): void
    {
        $body = "A body long enough to be the same document.\n";
        $this->fx->write('posts/2026-10-01-old.md', $this->fx->post('Old', '2026-10-01T09:00:00Z', "slug: old-slug\n", $body));
        $this->fx->reindex();
        unlink($this->fx->content . '/posts/2026-10-01-old.md');
        $this->fx->write('posts/2026-10-05-new.md', $this->fx->post('New Title', '2026-10-05T09:00:00Z', "slug: new-slug\n", $body), 1_700_000_100);
        self::assertSame(['/blog/old-slug' => '/blog/new-slug'], $this->fx->indexer()->scanChanged()->redirects);
    }

    public function testTwoVanishedFilesWithTheSameBodyAreTooAmbiguousToRedirect(): void
    {
        $body = "Shared boilerplate body.\n";
        $this->fx->write('posts/2026-10-01-one.md', $this->fx->post('One', '2026-10-01T09:00:00Z', "slug: one\n", $body));
        $this->fx->write('posts/2026-10-02-two.md', $this->fx->post('Two', '2026-10-02T09:00:00Z', "slug: two\n", $body));
        $this->fx->reindex();
        unlink($this->fx->content . '/posts/2026-10-01-one.md');
        unlink($this->fx->content . '/posts/2026-10-02-two.md');
        $this->fx->write('posts/2026-10-09-merged.md', $this->fx->post('Merged', '2026-10-09T09:00:00Z', "slug: merged\n", $body), 1_700_000_100);
        self::assertSame([], $this->fx->indexer()->scanChanged()->redirects);
    }

    public function testAnEditThatKeepsThePathAndChangesTheBodyIsNotAMove(): void
    {
        $this->fx->write('posts/2026-10-01-old.md', $this->fx->post('Old', '2026-10-01T09:00:00Z', "slug: old-slug\n", "Original.\n"));
        $this->fx->reindex();
        $this->fx->write('posts/2026-10-01-old.md', $this->fx->post('Old', '2026-10-01T09:00:00Z', "slug: old-slug\n", "Edited.\n"), 1_700_000_100);
        self::assertSame([], $this->fx->indexer()->scanChanged()->redirects);
    }

    public function testTheTickClearsEveryCachedPageWhenAMoveLeavesARedirect(): void
    {
        $this->fx->write('posts/2026-10-01-old.md', $this->fx->post('Old', '2026-10-01T09:00:00Z', "slug: old-slug\nid: doc-7\n"));
        $this->fx->reindex();
        $cached = static fn(Fixture $fx, string $p): string => (string) (new TestClient($fx->app()))->get($p)->headers['X-Kip-Cache'];
        $tick = fn(int $at) => Tick::fromConfig($this->fx->config(), fn(): int => $at)->run();
        $tick(1_800_000_000); // the first tick stores the settings hash, which would clear the cache by itself
        $cached($this->fx, '/robots.txt');
        self::assertSame('HIT', $cached($this->fx, '/robots.txt'));
        unlink($this->fx->content . '/posts/2026-10-01-old.md');
        $this->fx->write('posts/2026-10-05-new.md', $this->fx->post('New', '2026-10-05T09:00:00Z', "slug: new-slug\nid: doc-7\n"), 1_700_000_100);
        $tick(1_800_000_100);
        self::assertSame('MISS', $cached($this->fx, '/robots.txt'), 'a redirect row can change what any cached path answers');
    }

    public function testUpgradingAnOldIndexBackfillsBodyHashesSoBodyMoveDetectionWorks(): void
    {
        $body = "A body long enough to be the same document.\n";
        $this->fx->write('posts/2026-10-01-old.md', $this->fx->post('Old', '2026-10-01T09:00:00Z', "slug: old-slug\n", $body));
        $this->fx->reindex();
        $db = $this->fx->pdo();
        $db->exec('ALTER TABLE content_index DROP COLUMN body_hash');

        \Kip\Cms\ContentDb::migrate($db);
        $this->fx->indexer()->scanChanged();
        self::assertSame(0, (int) $db->query("SELECT COUNT(*) FROM content_index WHERE body_hash = ''")->fetchColumn());

        unlink($this->fx->content . '/posts/2026-10-01-old.md');
        $this->fx->write('posts/2026-10-05-new.md', $this->fx->post('New Title', '2026-10-05T09:00:00Z', "slug: new-slug\n", $body), 1_700_000_100);
        self::assertSame(['/blog/old-slug' => '/blog/new-slug'], $this->fx->indexer()->scanChanged()->redirects);
    }
}
