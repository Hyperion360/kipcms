<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Admin\Saver;
use Kip\Cms\CachePurger;
use Kip\Cms\Document;
use Kip\Cms\Revisions;
use Kip\Cms\Settings;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Cms\Tick;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class SaverTest extends TestCase
{
    private Fixture $fx;
    private Revisions $revisions;
    private Saver $saver;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
        $this->revisions = new Revisions($this->fx->pdo(), fn(): int => $this->fx->clock);
        $this->saver = new Saver(
            $this->fx->pdo(),
            $this->fx->indexer(),
            CachePurger::fromConfig($this->fx->config()),
            $this->revisions,
            new Settings($this->fx->content),
            $this->fx->content,
            fn(): int => $this->fx->clock,
        );
    }

    protected function tearDown(): void
    {
        @chmod($this->fx->content . '/posts', 0775);
        $this->fx->cleanup();
    }

    private function cache(string $path): string
    {
        return (string) (new TestClient($this->fx->app()))->get($path)->headers['X-Kip-Cache'];
    }

    private function alpha(): Document
    {
        return $this->saver->load('posts/2026-10-27-alpha.md') ?? self::fail('alpha missing');
    }

    private function indexedTitle(): string
    {
        return (string) $this->fx->pdo()->query("SELECT title FROM content_index WHERE path = 'posts/2026-10-27-alpha.md'")->fetchColumn();
    }

    public function testASaveSnapshotsReplacesIndexesAndPurgesInThatEffect(): void
    {
        $this->cache('/blog/alpha');
        self::assertSame('HIT', $this->cache('/blog/alpha'));
        $before = (string) file_get_contents($this->fx->content . '/posts/2026-10-27-alpha.md');

        $doc = $this->alpha();
        $saved = $this->saver->write($doc->path, $doc->withMeta([...$doc->meta, 'title' => 'Alpha Two', 'slug' => 'alpha']), 'boss@example.test', 'save');

        self::assertTrue($saved->changed);
        $h = $this->revisions->history('posts/2026-10-27-alpha.md');
        self::assertCount(1, $h);
        self::assertSame($before, $this->revisions->text('posts/2026-10-27-alpha.md', $h[0]['id']));
        self::assertSame($saved->hash, hash_file('sha256', $this->fx->content . '/posts/2026-10-27-alpha.md'));
        self::assertSame('Alpha Two', $this->indexedTitle());
        self::assertSame('MISS', $this->cache('/blog/alpha'));
        self::assertStringContainsString('Alpha Two', (new TestClient($this->fx->app()))->get('/blog/alpha')->body);
        self::assertFalse($this->pending());
    }

    public function testASaveStampsUpdatedAtInTheSiteTimezone(): void
    {
        $this->fx->write('settings.json', json_encode(['timezone' => 'America/Toronto']), 1_700_000_000);
        $doc = $this->alpha();
        $this->saver->write($doc->path, $doc->withMeta([...$doc->meta, 'title' => 'T']), 'u', 'save');
        self::assertSame('2030-03-17T13:46:40-04:00', $this->alpha()->meta['updated_at']);
    }

    public function testCreatingAFileTakesNoSnapshotBecauseThereIsNothingToKeep(): void
    {
        $doc = new Document(['title' => 'Fresh', 'status' => 'draft'], "Hello\n");
        $this->saver->write('posts/2026-11-01-fresh.md', $doc, 'u', 'save');
        self::assertSame([], $this->revisions->history('posts/2026-11-01-fresh.md'));
        self::assertTrue(is_file($this->fx->content . '/posts/2026-11-01-fresh.md'));
    }

    public function testSavingIdenticalContentChangesNothing(): void
    {
        $file = $this->fx->content . '/posts/2026-10-27-alpha.md';
        $doc = $this->alpha();
        $first = $this->saver->write($doc->path, $doc->withBody("Edited\n"), 'u', 'save');
        $mtime = filemtime($file);
        clearstatcache();
        $again = $this->saver->write($doc->path, $this->alpha(), 'u', 'save');
        self::assertFalse($again->changed);
        self::assertSame($first->hash, $again->hash);
        self::assertSame($mtime, filemtime($file));
        self::assertCount(1, $this->revisions->history($doc->path));
    }

    public function testOnlyEditableContentPathsAreAccepted(): void
    {
        foreach (['../evil.md', 'posts/../../x.md', 'posts/Up.md', 'drafts/about.md', 'docs/a/b/c.md', 'docs/Guide/x.md', 'pages/sub/about.md', 'posts/a.php', '/etc/passwd'] as $bad) {
            try {
                $this->saver->write($bad, new Document([], 'x'), 'u', 'save');
                self::fail("accepted $bad");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
            self::assertNull($this->saver->load($bad));
        }
    }

    public function testCrashBeforeTheFileReplaceLeavesTheFileAndOnlyADuplicateSnapshot(): void
    {
        $file = $this->fx->content . '/posts/2026-10-27-alpha.md';
        $before = (string) file_get_contents($file);
        $doc = $this->alpha();
        chmod($this->fx->content . '/posts', 0555);
        try {
            $this->saver->write($doc->path, $doc->withBody("Lost\n"), 'u', 'save');
            self::fail('write should have failed');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        chmod($this->fx->content . '/posts', 0775);
        self::assertSame($before, file_get_contents($file));
        self::assertSame('Alpha', $this->indexedTitle());

        // Retry: the snapshot taken before the failure is already the newest row, so no duplicate.
        $this->saver->write($doc->path, $doc->withBody("Kept\n"), 'u', 'save');
        self::assertCount(1, $this->revisions->history($doc->path));
        self::assertStringContainsString('Kept', (string) file_get_contents($file));
    }

    public function testCrashAfterTheFileReplaceBeforeTheIndexIsRepairedByTheDriftScan(): void
    {
        $pdo = $this->fx->pdo();
        $doc = $this->alpha();
        // Break step 3 only: the index table is gone, so indexing throws after the file was replaced.
        $pdo->exec('ALTER TABLE content_index RENAME TO content_index_gone');
        try {
            $this->saver->write($doc->path, $doc->withMeta([...$doc->meta, 'title' => 'Alpha Crash']), 'u', 'save');
            self::fail('indexing should have failed');
        } catch (\PDOException) {
            $this->addToAssertionCount(1);
        }
        $pdo->exec('ALTER TABLE content_index_gone RENAME TO content_index');

        self::assertSame('Alpha Crash', $this->alpha()->meta['title']);
        self::assertSame('Alpha', $this->indexedTitle());
        self::assertTrue($this->pending());

        $report = $this->fx->indexer()->scanChanged();
        self::assertSame(['posts/2026-10-27-alpha.md'], $report->indexed);
        self::assertSame('Alpha Crash', $this->indexedTitle());
    }

    public function testCrashAfterTheIndexBeforeThePurgeIsRepairedByTheNextTick(): void
    {
        $this->cache('/blog/alpha');
        self::assertSame('HIT', $this->cache('/blog/alpha'));
        // The state a crash between steps 3 and 4 leaves: file and index current, mark still set.
        $doc = $this->alpha();
        $file = $this->fx->content . '/' . $doc->path;
        $doc->withMeta([...$doc->meta, 'title' => 'Alpha Late', 'slug' => 'alpha'])->save($file);
        $this->fx->indexer()->indexFile($doc->path);
        $this->fx->pdo()->prepare('INSERT OR REPLACE INTO cms_meta (k, v) VALUES (?, ?)')->execute([Saver::PENDING, '1']);
        self::assertSame('HIT', $this->cache('/blog/alpha'));

        $report = Tick::fromConfig($this->fx->config(), fn(): int => $this->fx->clock)->run();

        self::assertTrue($report->purged);
        self::assertFalse($this->pending());
        self::assertSame('MISS', $this->cache('/blog/alpha'));
        self::assertStringContainsString('Alpha Late', (new TestClient($this->fx->app()))->get('/blog/alpha')->body);
    }

    private function pending(): bool
    {
        return $this->fx->pdo()->query("SELECT 1 FROM cms_meta WHERE k = '" . Saver::PENDING . "'")->fetchColumn() !== false;
    }

    public function testRenamingAPublishedPostRecordsTheOldAddressAsAnAlias(): void
    {
        $renamed = $this->alpha();
        $renamed = $renamed->withMeta(array_merge($renamed->meta, ['slug' => 'alpha-two']));
        $this->saver->write('posts/2026-10-27-alpha.md', $renamed, 'a@x.test', 'save');
        self::assertSame(['/blog/alpha'], $this->alpha()->meta['aliases']);
    }

    public function testRenamingADraftRecordsNoAlias(): void
    {
        $rel = 'posts/2026-11-01-d.md';
        $this->saver->write($rel, new Document(['title' => 'D', 'slug' => 'd', 'status' => 'draft'], ''), 'a', 'save');
        $draft = $this->saver->load($rel) ?? self::fail('missing');
        $this->saver->write($rel, $draft->withMeta(array_merge($draft->meta, ['slug' => 'e'])), 'a', 'save');
        self::assertArrayNotHasKey('aliases', ($this->saver->load($rel) ?? self::fail('missing'))->meta);
    }

    public function testEditablePathGrammarIsStrictAndMatchesTheRouter(): void
    {
        $ok = ['posts/hello.md', 'docs/guide/start_here.md', 'docs/get_going/a.md', 'authors/jane-doe.md'];
        $bad = ["posts/hello.md\n", 'docs/Getting Started/a.md', 'docs/guide/Start.md', 'posts/-x.md', 'docs/a/b/c.md', 'posts/x--y.md'];
        $r = new \ReflectionClassConstant(\Kip\Cms\Admin\Saver::class, 'REL');
        foreach ($ok as $p) {
            self::assertSame(1, preg_match((string) $r->getValue(), $p), $p);
        }
        foreach ($bad as $p) {
            self::assertSame(0, preg_match((string) $r->getValue(), $p), json_encode($p));
        }
    }
}
