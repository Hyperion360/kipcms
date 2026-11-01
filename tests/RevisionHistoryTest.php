<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Document;
use Kip\Cms\Tests\Support\AdminHelpers;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class RevisionHistoryTest extends TestCase
{
    use AdminHelpers;

    private Fixture $fx;
    private TestClient $http;
    private string $stem;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->write('authors/jane.md', "---\nname: Jane Doe\n---\n");
        $this->fx->reindex();
        $this->http = $this->admin($this->fx);
        $this->stem = $this->stemOf($this->http->postWithToken('/admin/cms/posts/create', ['title' => 'Hello World']));
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return list<array<string, mixed>> oldest first */
    private function rows(): array
    {
        return $this->fx->pdo()->query("SELECT id, reason, body FROM revisions WHERE path = 'posts/{$this->stem}.md' ORDER BY id")->fetchAll();
    }

    private function saveBody(string $body): void
    {
        $r = $this->http->postWithToken("/admin/cms/posts/save/{$this->stem}", $this->form(['body' => $body]));
        self::assertSame(302, $r->status);
    }

    public function testNSavesProduceNRevisionsAndTheHistoryListsThem(): void
    {
        foreach (['one', 'two', 'three', 'four'] as $body) {
            $this->saveBody("$body\n");
        }
        // Four saves after creation: four snapshots of what each save replaced.
        self::assertCount(4, $this->rows());
        $page = $this->http->get("/admin/cms/posts/history/{$this->stem}");
        self::assertSame(200, $page->status);
        self::assertSame(4, substr_count($page->body, 'Restore this version'));
        self::assertStringContainsString('boss@example.test', $page->body);
    }

    public function testASaveWithNoChangeAddsNoRevision(): void
    {
        $this->saveBody("same\n");
        $this->saveBody("same\n");
        self::assertCount(1, $this->rows());
    }

    public function testRestoringAScheduledVersionWhoseTimeHasPassedPublishesItLikeTheTickWould(): void
    {
        $scheduled = str_replace('author: danilo', 'author: jane', $this->fx->post('Hello World', '2026-06-01T09:00:00Z', '', "the scheduled text\n", 'scheduled'));
        (new \Kip\Cms\Revisions($this->fx->pdo()))->snapshot("posts/{$this->stem}.md", $scheduled, 'boss@example.test', 'save');
        $id = $this->rows()[0]['id'];

        $r = $this->http->postWithToken("/admin/cms/posts/restore/{$this->stem}", ['revision' => (string) $id]);
        self::assertSame(302, $r->status, 'a past scheduled time is not a reason to refuse the restore');
        $restored = Document::load($this->fx->content . "/posts/{$this->stem}.md");
        self::assertSame("the scheduled text\n", $restored->body);
        self::assertSame('published', $restored->meta['status']);
    }

    public function testRestoringAScheduledVersionStillInTheFutureKeepsItScheduled(): void
    {
        $scheduled = str_replace('author: danilo', 'author: jane', $this->fx->post('Hello World', '2099-06-01T09:00:00Z', '', "later text\n", 'scheduled'));
        (new \Kip\Cms\Revisions($this->fx->pdo()))->snapshot("posts/{$this->stem}.md", $scheduled, 'boss@example.test', 'save');
        $id = $this->rows()[0]['id'];

        $r = $this->http->postWithToken("/admin/cms/posts/restore/{$this->stem}", ['revision' => (string) $id]);
        self::assertSame(302, $r->status, $r->body);
        self::assertSame('scheduled', Document::load($this->fx->content . "/posts/{$this->stem}.md")->meta['status']);
    }

    public function testRestoreWritesTheOldTextBackAsANewRevisionedSave(): void
    {
        $this->saveBody("first version\n");
        $this->saveBody("second version\n");
        $file = $this->fx->content . "/posts/{$this->stem}.md";
        $firstRaw = $this->rows()[1]['body'];   // the file as it was before the second save
        self::assertStringContainsString('first version', (string) $firstRaw);
        $id = $this->rows()[1]['id'];

        $r = $this->http->postWithToken("/admin/cms/posts/restore/{$this->stem}", ['revision' => (string) $id]);
        self::assertSame(302, $r->status);
        $restored = Document::load($file);
        self::assertSame("first version\n", $restored->body);
        self::assertSame('Hello World', $restored->meta['title']);
        self::assertStringContainsString('Restored.', $this->follow($this->http, $r)->body);

        $rows = $this->rows();
        self::assertCount(3, $rows);
        self::assertSame('restore', $rows[2]['reason']);
        self::assertStringContainsString('second version', (string) $rows[2]['body'], 'the text the restore replaced is kept');

        // Restoring is itself undoable: restore the version the restore replaced.
        $this->http->postWithToken("/admin/cms/posts/restore/{$this->stem}", ['revision' => (string) $rows[2]['id']]);
        self::assertSame("second version\n", Document::load($file)->body);
    }

    public function testRestoreOfAnUnknownRevisionOrAnotherFilesRevisionChangesNothing(): void
    {
        $this->saveBody("kept\n");
        $file = $this->fx->content . "/posts/{$this->stem}.md";
        $before = file_get_contents($file);
        $bad = $this->http->postWithToken("/admin/cms/posts/restore/{$this->stem}", ['revision' => '9999']);
        self::assertSame(422, $bad->status);
        self::assertStringContainsString('not in the history', $bad->body);
        self::assertSame($before, file_get_contents($file));
        self::assertSame(404, $this->http->postWithToken('/admin/cms/posts/restore/nope', ['revision' => '1'])->status);
        self::assertSame(404, $this->http->get('/admin/cms/posts/history/nope')->status);
    }

    public function testRestoreRefusesAVersionThatNoLongerPassesTheRules(): void
    {
        $this->saveBody("body\n");
        $file = $this->fx->content . "/posts/{$this->stem}.md";
        $this->fx->pdo()->prepare("INSERT INTO revisions (path, hash, body, saved_by, saved_at, reason) VALUES (?, 'x', ?, 'a', '2026-01-01T00:00:00Z', 'save')")
            ->execute(["posts/{$this->stem}.md", "---\ntitle: Old\nstatus: scheduled\npublished_at: 2001-01-01T00:00:00Z\n---\nx\n"]);
        $id = (int) $this->fx->pdo()->lastInsertId();
        $before = file_get_contents($file);
        $bad = $this->http->postWithToken("/admin/cms/posts/restore/{$this->stem}", ['revision' => (string) $id]);
        self::assertSame(422, $bad->status);
        self::assertStringContainsString('so it was not restored', $bad->body);
        self::assertSame($before, file_get_contents($file));
    }

    public function testHistoryEscapesTheTitleAndNeedsAnAdmin(): void
    {
        $this->saveBody("x\n");
        $raw = (string) file_get_contents($this->fx->content . "/posts/{$this->stem}.md");
        file_put_contents($this->fx->content . "/posts/{$this->stem}.md", str_replace('title: Hello World', 'title: "<script>alert(1)</script>"', $raw));
        $page = $this->http->get("/admin/cms/posts/history/{$this->stem}");
        self::assertStringNotContainsString('<script>alert(1)', $page->body);
        self::assertStringContainsString('&lt;script&gt;', $page->body);
        self::assertSame(404, (new TestClient($this->fx->app()))->get("/admin/cms/posts/history/{$this->stem}")->status);
    }
}
