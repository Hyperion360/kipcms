<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\ContentDb;
use Kip\Cms\Document;
use Kip\Cms\Indexer;
use Kip\Cms\MissingCapabilityException;
use Kip\Cms\Validator;
use PHPUnit\Framework\TestCase;

final class IndexerTest extends TestCase
{
    private string $dir;
    private \PDO $db;
    private int $clock = 1_900_000_000; // far future: fixture mtimes are never racy

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kip-idx-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/content/posts', 0775, true);
        mkdir($this->dir . '/content/authors', 0775, true);
        mkdir($this->dir . '/content/pages', 0775, true);
        $this->db = ContentDb::open(':memory:');
        ContentDb::migrate($this->db);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function indexer(?\Closure $clock = null): Indexer
    {
        return new Indexer($this->db, $this->dir . '/content', $clock ?? fn(): int => $this->clock);
    }

    private function write(string $rel, string $raw, ?int $mtime = null): void
    {
        $abs = $this->dir . '/content/' . $rel;
        file_put_contents($abs, $raw);
        touch($abs, $mtime ?? 1_700_000_000);
    }

    private function post(string $title, string $extra = '', string $body = "Body of the post.\n"): string
    {
        return "---\ntitle: $title\nstatus: published\npublished_at: 2026-10-27T09:00:00-05:00\nauthor: danilo\nsummary: About $title\n$extra---\n$body";
    }

    private function seed(): void
    {
        $this->write('authors/danilo.md', "---\nname: Danilo\nbio: Writes things\nurl: https://example.com\n---\nAbout.\n");
        $this->write('posts/2026-10-27-alpha.md', $this->post('Alpha', "tags: [cms, seo]\n", "# Heading\n\nHello **world** with searchable zebra.\n"));
        $this->write('posts/2026-10-28-beta.md', $this->post('Beta'));
        $this->write('pages/about.md', "---\ntitle: About\ntype: page\nstatus: published\n---\nAbout page.\n");
    }

    private function rows(string $table): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    }

    private function changes(): int
    {
        return (int) $this->db->query('SELECT total_changes()')->fetchColumn();
    }

    public function testIndexesFixtureTree(): void
    {
        $this->seed();
        $r = $this->indexer()->scanChanged();
        $this->assertCount(4, $r->indexed);
        $this->assertSame([], $r->errors);
        $this->assertSame(3, $this->rows('content_index'));
        $this->assertSame(1, $this->rows('authors'));
        $a = $this->db->query("SELECT * FROM content_index WHERE slug = 'alpha'")->fetch();
        $this->assertSame('posts/2026-10-27-alpha.md', $a['path']);
        $this->assertSame('post', $a['type']);
        $this->assertSame('2026-10-27T09:00:00-05:00', $a['published_at']);
        $this->assertSame('2026-10-27T14:00:00Z', $a['published_at_utc']);
        $this->assertSame('Alpha', json_decode($a['meta'], true)['title']);
        $author = $this->db->query("SELECT * FROM authors WHERE id = 'danilo'")->fetch();
        $this->assertSame('Danilo', $author['name']);
        $this->assertSame('authors/danilo.md', $author['path']);
        $this->assertEqualsCanonicalizing(['cms', 'seo'], $this->db->query("SELECT tag FROM content_tags WHERE path = 'posts/2026-10-27-alpha.md'")->fetchAll(\PDO::FETCH_COLUMN));
        $page = $this->db->query("SELECT type, slug FROM content_index WHERE path = 'pages/about.md'")->fetch();
        $this->assertSame(['type' => 'page', 'slug' => 'about'], $page);
    }

    public function testRenderedHtmlLandsInContentHtml(): void
    {
        $this->seed();
        $this->indexer()->scanChanged();
        $html = $this->db->query("SELECT html FROM content_html WHERE path = 'posts/2026-10-27-alpha.md'")->fetchColumn();
        $this->assertStringContainsString('<h1>Heading</h1>', $html);
        $this->assertStringContainsString('<strong>world</strong>', $html);
    }

    public function testFtsRowsMirrorContentIndexRowid(): void
    {
        $this->seed();
        $this->indexer()->scanChanged();
        $row = $this->db->query("SELECT c.path, c.rowid AS rid, s.rowid AS sid FROM content_search s JOIN content_index c ON c.rowid = s.rowid WHERE content_search MATCH 'zebra'")->fetch();
        $this->assertSame('posts/2026-10-27-alpha.md', $row['path']);
        $this->assertSame($row['rid'], $row['sid']);
        $this->assertSame(3, $this->rows('content_search'));
        // plain text, not HTML
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM content_search WHERE content_search MATCH 'strong'")->fetchColumn());
    }

    public function testSecondRunWritesZeroRows(): void
    {
        $this->seed();
        $ix = $this->indexer();
        $ix->scanChanged();
        $before = $this->changes();
        $r = $ix->scanChanged();
        $this->assertSame($before, $this->changes());
        $this->assertSame([], $r->indexed);
        $this->assertSame(4, $r->unchanged);
    }

    public function testEditingOneFileUpdatesExactlyOneRow(): void
    {
        $this->seed();
        $ix = $this->indexer();
        $ix->scanChanged();
        $this->write('posts/2026-10-28-beta.md', $this->post('Beta Revised'), 1_700_000_500);
        $r = $ix->scanChanged();
        $this->assertSame(['posts/2026-10-28-beta.md'], $r->indexed);
        $this->assertSame(3, $r->unchanged);
        $this->assertSame('Beta Revised', $this->db->query("SELECT title FROM content_index WHERE path = 'posts/2026-10-28-beta.md'")->fetchColumn());
        $this->assertSame(3, $this->rows('content_search'));
    }

    public function testSameSecondDoubleEditIsStillIndexed(): void
    {
        $now = time();
        $ix = $this->indexer(fn(): int => $now);
        $this->write('posts/a.md', $this->post('Alpha1'), $now);
        $ix->scanChanged();
        // same size, same mtime second, different bytes
        $this->write('posts/a.md', $this->post('Alpha2'), $now);
        $this->assertSame(strlen($this->post('Alpha1')), strlen($this->post('Alpha2')));
        $r = $ix->scanChanged();
        $this->assertSame(['posts/a.md'], $r->indexed);
        $this->assertSame('Alpha2', $this->db->query('SELECT title FROM content_index')->fetchColumn());
    }

    public function testDeletingAFileRemovesEverythingDerived(): void
    {
        $this->seed();
        $ix = $this->indexer();
        $ix->scanChanged();
        unlink($this->dir . '/content/posts/2026-10-27-alpha.md');
        $r = $ix->scanChanged();
        $this->assertSame(['posts/2026-10-27-alpha.md'], $r->removed);
        foreach (['content_index', 'content_tags', 'content_html'] as $t) {
            $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM $t WHERE path = 'posts/2026-10-27-alpha.md'")->fetchColumn(), $t);
        }
        $this->assertSame(2, $this->rows('content_search'));
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM content_search WHERE content_search MATCH 'zebra'")->fetchColumn());
    }

    public function testIndexFileHandlesAddEditAndRemove(): void
    {
        $ix = $this->indexer();
        $this->write('posts/x.md', $this->post('Xray'));
        $this->assertSame(['posts/x.md'], $ix->indexFile('posts/x.md')->indexed);
        $this->assertSame(1, $this->rows('content_index'));
        $this->assertSame(1, $ix->indexFile('posts/x.md')->unchanged);
        unlink($this->dir . '/content/posts/x.md');
        $this->assertSame(['posts/x.md'], $ix->indexFile('posts/x.md')->removed);
        $this->assertSame(0, $this->rows('content_index'));
        $this->assertSame(0, $this->rows('content_search'));
    }

    public function testSlugCollisionHasDeterministicPathOrderWinner(): void
    {
        $this->write('posts/2026-10-02-b.md', $this->post('Same', "slug: same\n"));
        $this->write('posts/2026-10-01-a.md', $this->post('Same', "slug: same\n"));
        foreach ([1, 2] as $_) {
            $r = $this->indexer()->scanChanged();
            $this->assertSame(['posts/2026-10-02-b.md' => 'posts/2026-10-01-a.md'], $r->collisions);
            $this->assertSame(['posts/2026-10-01-a.md'], $this->db->query('SELECT path FROM content_index')->fetchAll(\PDO::FETCH_COLUMN));
        }
        $this->assertSame(['posts/2026-10-02-b.md' => 'posts/2026-10-01-a.md'], $this->indexer()->storedCollisions());
        // winner deleted: loser is promoted on the next scan
        unlink($this->dir . '/content/posts/2026-10-01-a.md');
        $r = $this->indexer()->scanChanged();
        $this->assertSame([], $r->collisions);
        $this->assertSame(['posts/2026-10-02-b.md'], $this->db->query('SELECT path FROM content_index')->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame([], $this->indexer()->storedCollisions());
    }

    public function testNewEarlierPathEvictsAnIndexedHolder(): void
    {
        $this->write('posts/2026-10-02-b.md', $this->post('Same', "slug: same\n"));
        $ix = $this->indexer();
        $ix->scanChanged();
        $this->write('posts/2026-10-01-a.md', $this->post('Same', "slug: same\n"));
        $r = $ix->indexFile('posts/2026-10-01-a.md');
        $this->assertSame(['posts/2026-10-02-b.md' => 'posts/2026-10-01-a.md'], $r->collisions);
        $this->assertSame(['posts/2026-10-01-a.md'], $this->db->query('SELECT path FROM content_index')->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame(1, $this->rows('content_search'));
    }

    public function testDraftsNeverCollide(): void
    {
        $this->write('posts/a.md', "---\ntitle: T\nslug: same\nstatus: draft\n---\n");
        $this->write('posts/b.md', "---\ntitle: T\nslug: same\nstatus: draft\n---\n");
        $r = $this->indexer()->scanChanged();
        $this->assertSame([], $r->collisions);
        $this->assertSame(2, $this->rows('content_index'));
    }

    public function testBadFilesAreReportedAndExistingRowsSurvive(): void
    {
        $this->write('posts/ok.md', $this->post('Fine'));
        $ix = $this->indexer();
        $ix->scanChanged();
        $this->write('posts/ok.md', "---\ntitle: [unclosed\n---\nx", 1_700_000_900);
        $this->write('posts/badtype.md', "---\ntitle: X\ntype: video\n---\n");
        $this->write('posts/badstatus.md', "---\ntitle: X\nstatus: live\n---\n");
        $r = $ix->scanChanged();
        $this->assertSame([], $r->indexed);
        $this->assertEqualsCanonicalizing(['posts/ok.md', 'posts/badtype.md', 'posts/badstatus.md'], array_keys($r->errors));
        $this->assertStringContainsString('KIP_E_FRONTMATTER_SYNTAX', $r->errors['posts/ok.md']);
        $this->assertSame('Fine', $this->db->query("SELECT title FROM content_index WHERE path = 'posts/ok.md'")->fetchColumn());
    }

    public function testRebuildPreservesPersistentTables(): void
    {
        $this->seed();
        $this->db->exec("INSERT INTO revisions (path, hash, body, saved_by, saved_at) VALUES ('posts/x.md', 'h', 'old body', 'me', '2026-10-01')");
        $this->db->exec("INSERT INTO media_index (path, mime, bytes, alt, uploaded_by, uploaded_at) VALUES ('media/a.jpg', 'image/jpeg', 10, 'alt text', 'me', '2026-10-01')");
        $this->db->exec("INSERT INTO members (email, created_at) VALUES ('a@example.com', '2026-10-01')");
        $this->db->exec("INSERT INTO redirects (from_path, to_path, created_at) VALUES ('/old', '/new', '2026-10-01')");
        $this->db->exec("INSERT INTO events (ts, name, path) VALUES ('2026-10-01', 'view', '/')");
        $this->db->exec("INSERT INTO gsc_pages VALUES ('2026-10-01', '/', 1, 2, 0.5, 3.0)");
        $this->db->exec("INSERT INTO gsc_queries VALUES ('2026-10-01', 'q', 1, 2, 3.0)");
        $ix = $this->indexer();
        $ix->scanChanged();
        // stale junk the rebuild must clear
        $this->db->exec("INSERT INTO content_tags VALUES ('ghost', 'gone.md')");
        $r = $ix->rebuild();
        $this->assertCount(4, $r->indexed);
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM content_tags WHERE tag = 'ghost'")->fetchColumn());
        foreach (ContentDb::PERSISTENT as $t) {
            $this->assertSame(1, $this->rows($t), $t);
        }
        $this->assertSame('old body', $this->db->query('SELECT body FROM revisions')->fetchColumn());
        $this->assertSame('alt text', $this->db->query('SELECT alt FROM media_index')->fetchColumn());
        $this->assertSame(3, $this->rows('content_search'));
    }

    public function testRebuildMatchesIncrementalIndex(): void
    {
        $this->seed();
        $ix = $this->indexer();
        $ix->scanChanged();
        $snap = fn(): array => $this->db->query('SELECT path, type, status, slug, title, published_at_utc, meta, file_hash FROM content_index ORDER BY path')->fetchAll();
        $before = $snap();
        $ix->rebuild();
        $this->assertSame($before, $snap());
    }

    public function testMissingFts5FailsLoudWithHostGuidance(): void
    {
        $db = ContentDb::open(':memory:');
        try {
            ContentDb::migrate($db, 'fts5_not_installed');
            $this->fail('expected MissingCapabilityException');
        } catch (MissingCapabilityException $e) {
            $this->assertStringContainsString('KIP_E_FTS5_MISSING', $e->getMessage());
            $this->assertStringContainsString('Ask your host', $e->getMessage());
        }
        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'content_index'")->fetchColumn());
    }

    public function testMigrateIsIdempotent(): void
    {
        ContentDb::migrate($this->db);
        ContentDb::migrate($this->db);
        $this->assertSame(0, $this->rows('content_index'));
    }

    public function testFilesWithoutSlugGetOneFromTitleThenFilename(): void
    {
        $this->write('posts/2026-10-27-from-file.md', "---\nstatus: draft\n---\nx");
        $this->write('posts/t.md', "---\ntitle: Hello There\nstatus: draft\n---\nx");
        $this->indexer()->scanChanged();
        $slugs = $this->db->query('SELECT slug FROM content_index ORDER BY path')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['from-file', 'hello-there'], $slugs);
    }

    public function testIndexedTreePassesThePublishGate(): void
    {
        $this->seed();
        $this->indexer()->scanChanged();
        $d = Document::load($this->dir . '/content/posts/2026-10-27-alpha.md', 'posts/2026-10-27-alpha.md');
        $this->assertSame([], (new Validator($this->db))->forPublish($d, new \DateTimeImmutable('2026-11-01T00:00:00Z')));
    }

    public function testUnknownFrontmatterKeysSurviveInMetaJson(): void
    {
        $this->write('posts/s.md', $this->post('Src', "sources:\n  - url: https://example.com/a\n    title: A\nfact_check:\n  status: verified\ncitations:\n  - key: smith\n    page: 3\n"));
        $this->indexer()->scanChanged();
        $meta = json_decode((string) $this->db->query('SELECT meta FROM content_index')->fetchColumn(), true);
        $this->assertSame([['url' => 'https://example.com/a', 'title' => 'A']], $meta['sources']);
        $this->assertSame(['status' => 'verified'], $meta['fact_check']);
        $this->assertSame([['key' => 'smith', 'page' => 3]], $meta['citations']);
    }

    public function testAPublishedSlugOutsideTheGrammarIsRejectedAtIndexTime(): void
    {
        foreach (['//evil.com', 'Has Caps', 'a/b', '..', 'x?y'] as $bad) {
            $this->write('posts/bad.md', $this->post('Bad', "slug: '$bad'\n"));
            $report = $this->indexer()->rebuild();
            $this->assertArrayHasKey('posts/bad.md', $report->errors, $bad);
            $this->assertStringContainsString('KIP_E_SLUG_FORMAT', $report->errors['posts/bad.md']);
            $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM content_index WHERE path = 'posts/bad.md'")->fetchColumn(), $bad);
        }
        $this->write('posts/bad.md', $this->post('Bad', "slug: fine-slug\n"));
        $this->assertSame([], $this->indexer()->rebuild()->errors);
    }

    public function testADraftWithAnOddSlugIsStillIndexedSoItCanBeFixedInTheAdmin(): void
    {
        $this->write('posts/draft.md', "---\ntitle: D\nstatus: draft\nslug: '//evil.com'\n---\nBody.\n");
        $this->assertSame([], $this->indexer()->rebuild()->errors);
    }
}
