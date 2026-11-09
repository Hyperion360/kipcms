<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\ContentDb;
use Kip\Cms\Query;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Cache\TableTagger;
use Kip\Database;
use PHPUnit\Framework\TestCase;

/**
 * Related posts are worked out by the indexer and stored, so a post page reads them with a join.
 * These tests hold the stored answer to the plain definition: the three newest other published
 * posts that share a tag, newest first, path breaking ties.
 */
final class RelatedPostsTest extends TestCase
{
    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->write('authors/danilo.md', "---\nname: Danilo\n---\nAbout.\n");
        for ($i = 1; $i <= 9; $i++) {
            $tags = match (true) {
                $i % 3 === 0 => 'tags: [a, b]',
                $i % 2 === 0 => 'tags: [b]',
                default => 'tags: [a]',
            };
            // Posts 7 and 8 share one timestamp so the path tie-break matters.
            $day = $i >= 7 ? 7 : $i;
            $this->fx->write("posts/p$i.md", $this->fx->post("P$i", "2026-10-0{$day}T09:00:00Z", "slug: p$i\n$tags\n"));
        }
        $this->fx->write('posts/lonely.md', $this->fx->post('Lonely', '2026-10-09T09:00:00Z', "slug: lonely\n"));
        $this->fx->write('posts/hidden.md', $this->fx->post('Hidden', '2026-10-09T10:00:00Z', "slug: hidden\ntags: [a, b]\n", "x\n", 'draft'));
        $this->fx->reindex();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return array<string, list<string>> slug => related slugs, from the stored table */
    private function stored(): array
    {
        $out = [];
        $q = new Query(new Database('sqlite:' . $this->fx->data . '/cms.sqlite'));
        foreach ($this->fx->pdo()->query("SELECT slug FROM content_index WHERE type = 'post' AND status = 'published' ORDER BY slug")->fetchAll(\PDO::FETCH_COLUMN) as $slug) {
            $out[$slug] = array_column($q->post($slug)['related'] ?? [], 'slug');
        }
        return $out;
    }

    /** @return array<string, list<string>> the same answer worked out the slow, obvious way */
    private function reference(): array
    {
        $db = $this->fx->pdo();
        $out = [];
        foreach ($db->query("SELECT path, slug FROM content_index WHERE type = 'post' AND status = 'published'")->fetchAll() as $row) {
            $st = $db->prepare("SELECT r.slug FROM content_index r WHERE r.path != ? AND r.type = 'post' AND r.status = 'published'
                                  AND EXISTS (SELECT 1 FROM content_tags a JOIN content_tags b ON b.tag = a.tag WHERE a.path = ? AND b.path = r.path)
                                ORDER BY r.published_at_utc DESC, r.path LIMIT " . Query::RELATED);
            $st->execute([$row['path'], $row['path']]);
            $out[$row['slug']] = $st->fetchAll(\PDO::FETCH_COLUMN);
        }
        ksort($out);
        return $out;
    }

    public function testStoredRelatedMatchesTheDefinitionOnASiteWithManyPostsPerTag(): void
    {
        self::assertSame($this->reference(), $this->stored());
        self::assertSame([], $this->stored()['lonely']);
        self::assertNotContains('hidden', array_merge(...array_values($this->stored())));
    }

    public function testEditingOnePostKeepsEveryoneElsesRelatedPostsCurrent(): void
    {
        $this->fx->write('posts/p1.md', $this->fx->post('P1 again', '2026-10-20T09:00:00Z', "slug: p1\ntags: [a, b]\n"), 1_700_000_100);
        $this->fx->indexer()->indexFile('posts/p1.md');
        self::assertSame($this->reference(), $this->stored());
        self::assertContains('p1', $this->stored()['p2']);
    }

    public function testDeletingAndDraftingAPostDropsItFromOthers(): void
    {
        unlink($this->fx->content . '/posts/p9.md');
        $this->fx->indexer()->scanChanged();
        self::assertSame($this->reference(), $this->stored());
        self::assertNotContains('p9', array_merge(...array_values($this->stored())));

        $this->fx->write('posts/p8.md', $this->fx->post('P8', '2026-10-07T09:00:00Z', "slug: p8\ntags: [b]\n", "x\n", 'draft'), 1_700_000_200);
        $this->fx->indexer()->indexFile('posts/p8.md');
        self::assertSame($this->reference(), $this->stored());
        self::assertArrayNotHasKey('p8', $this->stored());
    }

    public function testAnIncrementalPassLeavesTheSameRowsAsAFullRebuild(): void
    {
        $this->fx->write('posts/p4.md', $this->fx->post('P4', '2026-10-25T09:00:00Z', "slug: p4\ntags: [a]\n"), 1_700_000_300);
        $this->fx->indexer()->scanChanged();
        $dump = fn(): array => $this->fx->pdo()->query('SELECT path, rank, slug, title FROM content_related ORDER BY path, rank')->fetchAll();
        $incremental = $dump();
        $this->fx->reindex();
        self::assertSame($incremental, $dump());
    }

    public function testAPassThatChangesNothingDoesNotTouchTheTable(): void
    {
        $before = (int) $this->fx->pdo()->query('SELECT total_changes()')->fetchColumn();
        $this->fx->indexer()->scanChanged();
        self::assertSame($before, (int) $this->fx->pdo()->query('SELECT total_changes()')->fetchColumn());
    }

    public function testPostPagesAreCacheTaggedWithTheRelatedTableAndThatTableIsPurged(): void
    {
        $sql = Query::postSql('p1')[0];
        self::assertContains('content_related', TableTagger::tables($sql));
        self::assertContains('content_related', ContentDb::DISPOSABLE);
    }

    public function testListingIndexesCarryPathSoNothingNeedsASortStep(): void
    {
        $db = $this->fx->pdo();
        foreach (['idx_content_feed', 'idx_content_author'] as $name) {
            $cols = array_column($db->query("PRAGMA index_info($name)")->fetchAll(), 'name');
            self::assertSame('path', end($cols), $name);
        }
        [$sql, $params] = Query::feedSql(1);
        $plan = implode("\n", array_column($db->query('EXPLAIN QUERY PLAN ' . $sql)->fetchAll(), 'detail'));
        self::assertStringNotContainsString('TEMP B-TREE', $plan);
    }

    public function testAnOlderDatabaseGetsTheNewIndexesAndRelatedRowsAsSoonAsItIsMigrated(): void
    {
        $db = $this->fx->pdo();
        $db->exec('DROP INDEX idx_content_feed');
        $db->exec('CREATE INDEX idx_content_feed ON content_index(type, status, published_at_utc DESC)');
        $db->exec('DROP TABLE content_related');
        ContentDb::migrate($db);
        $cols = array_column($db->query('PRAGMA index_info(idx_content_feed)')->fetchAll(), 'name');
        self::assertSame('path', end($cols));
        // No scan in between: a build reads the index straight after the upgrade.
        self::assertSame($this->reference(), $this->stored());
    }
}
