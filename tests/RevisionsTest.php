<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Revisions;
use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

final class RevisionsTest extends TestCase
{
    private Fixture $fx;
    private Revisions $rev;
    private int $now = 1_900_000_000;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->rev = new Revisions($this->fx->pdo(), fn(): int => $this->now);
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    public function testSnapshotStoresWholeTextWithReasonAuthorAndTime(): void
    {
        self::assertTrue($this->rev->snapshot('posts/a.md', "---\ntitle: A\n---\nbody\n", 'boss@example.test', 'publish'));
        $h = $this->rev->history('posts/a.md');
        self::assertCount(1, $h);
        self::assertSame('publish', $h[0]['reason']);
        self::assertSame('boss@example.test', $h[0]['saved_by']);
        self::assertSame('2030-03-17T17:46:40Z', $h[0]['saved_at']);
        self::assertSame("---\ntitle: A\n---\nbody\n", $this->rev->text('posts/a.md', $h[0]['id']));
    }

    public function testIdenticalNewestSnapshotIsSkipped(): void
    {
        self::assertTrue($this->rev->snapshot('posts/a.md', 'one', 'u', 'save'));
        self::assertFalse($this->rev->snapshot('posts/a.md', 'one', 'u', 'save'));
        self::assertCount(1, $this->rev->history('posts/a.md'));
    }

    public function testGoingBackToAnEarlierTextIsStillRecorded(): void
    {
        $this->rev->snapshot('posts/a.md', 'one', 'u', 'save');
        $this->rev->snapshot('posts/a.md', 'two', 'u', 'save');
        self::assertTrue($this->rev->snapshot('posts/a.md', 'one', 'u', 'save'));
        self::assertCount(3, $this->rev->history('posts/a.md'));
    }

    public function testOnlyTheNewestTwentyFiveRowsPerFileAreKept(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->rev->snapshot('posts/a.md', "v$i", 'u', 'save');
        }
        $this->rev->snapshot('posts/b.md', 'other', 'u', 'save');
        $h = $this->rev->history('posts/a.md');
        self::assertCount(25, $h);
        self::assertSame('v30', $this->rev->text('posts/a.md', $h[0]['id']));
        self::assertSame('v6', $this->rev->text('posts/a.md', $h[24]['id']));
        self::assertCount(1, $this->rev->history('posts/b.md'));
    }

    public function testUnknownReasonIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->rev->snapshot('posts/a.md', 'x', 'u', 'whim');
    }

    public function testTextOfAnotherFilesRevisionIsNotReturned(): void
    {
        $this->rev->snapshot('posts/a.md', 'secret', 'u', 'save');
        $id = $this->rev->history('posts/a.md')[0]['id'];
        self::assertNull($this->rev->text('posts/b.md', $id));
    }

    public function testRebuildDoesNotTouchRevisions(): void
    {
        $this->rev->snapshot('posts/a.md', 'kept', 'u', 'save');
        $this->fx->reindex();
        self::assertCount(1, $this->rev->history('posts/a.md'));
    }

    public function testAnOldDatabaseWithoutTheReasonColumnIsUpgraded(): void
    {
        $db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE revisions (id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT NOT NULL, hash TEXT NOT NULL, body TEXT NOT NULL, saved_by TEXT NOT NULL, saved_at TEXT NOT NULL)');
        $db->exec("INSERT INTO revisions (path, hash, body, saved_by, saved_at) VALUES ('p', 'h', 'b', 'u', 't')");
        \Kip\Cms\ContentDb::migrate($db);
        $row = $db->query('SELECT reason FROM revisions')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('save', $row['reason']);
    }
}
