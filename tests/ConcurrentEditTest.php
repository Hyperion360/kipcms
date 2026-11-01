<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Document;
use Kip\Cms\Tests\Support\AdminHelpers;
use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

final class ConcurrentEditTest extends TestCase
{
    use AdminHelpers;

    private Fixture $fx;
    private string $stem = '2026-10-27-alpha';

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function hashOf(string $html): string
    {
        self::assertSame(1, preg_match('~name="file_hash" value="([0-9a-f]{64})"~', $html, $m));
        return $m[1];
    }

    private function file(): string
    {
        return $this->fx->content . "/posts/{$this->stem}.md";
    }

    private function form(array $over = []): array
    {
        return $over + ['title' => 'Alpha', 'original_title' => 'Alpha', 'slug' => 'alpha', 'summary' => 'Sum.', 'author' => 'danilo', 'tags' => '', 'body' => "Mine.\n"];
    }

    private function history(): array
    {
        return array_column($this->fx->pdo()->query("SELECT reason FROM revisions WHERE path = 'posts/{$this->stem}.md' ORDER BY id")->fetchAll(), 'reason');
    }

    public function testAnExternalEditMidSessionShowsTheConflictScreenAndWritesNothing(): void
    {
        $http = $this->admin($this->fx);
        $hash = $this->hashOf($http->get("/admin/cms/posts/edit/{$this->stem}")->body);

        $external = Document::load($this->file());
        $external->withBody("Edited elsewhere.\n")->save($this->file());
        $theirBytes = file_get_contents($this->file());

        $r = $http->postWithToken("/admin/cms/posts/save/{$this->stem}", $this->form(['file_hash' => $hash]));
        self::assertSame(409, $r->status);
        self::assertStringContainsString('changed while you were editing', $r->body);
        self::assertStringContainsString('Edited elsewhere.', $r->body);
        self::assertStringContainsString('Mine.', $r->body);
        self::assertSame($theirBytes, file_get_contents($this->file()), 'conflict must not touch the file');
        self::assertSame([], $this->history());
    }

    public function testOverwriteAfterReviewSavesMineAndKeepsTheOtherVersionInHistory(): void
    {
        $http = $this->admin($this->fx);
        $hash = $this->hashOf($http->get("/admin/cms/posts/edit/{$this->stem}")->body);
        Document::load($this->file())->withBody("Edited elsewhere.\n")->save($this->file());

        $conflict = $http->postWithToken("/admin/cms/posts/save/{$this->stem}", $this->form(['file_hash' => $hash]));
        $reviewed = $this->hashOf($conflict->body);
        self::assertNotSame($hash, $reviewed);

        $ok = $http->postWithToken("/admin/cms/posts/overwrite/{$this->stem}", $this->form(['file_hash' => $reviewed]));
        self::assertSame(302, $ok->status);
        self::assertSame("Mine.\n", Document::load($this->file())->body);
        self::assertSame(['overwrite'], $this->history());
        $text = $this->fx->pdo()->query("SELECT body FROM revisions WHERE path = 'posts/{$this->stem}.md'")->fetchColumn();
        self::assertStringContainsString('Edited elsewhere.', (string) $text);
    }

    public function testOverwriteWithAStaleReviewHashConflictsAgain(): void
    {
        $http = $this->admin($this->fx);
        $hash = $this->hashOf($http->get("/admin/cms/posts/edit/{$this->stem}")->body);
        Document::load($this->file())->withBody("One.\n")->save($this->file());
        Document::load($this->file())->withBody("Two.\n")->save($this->file());
        $r = $http->postWithToken("/admin/cms/posts/overwrite/{$this->stem}", $this->form(['file_hash' => $hash]));
        self::assertSame(409, $r->status);
        self::assertSame("Two.\n", Document::load($this->file())->body);
    }

    public function testTwoTabsOnTheSameHashSecondSaveConflictsThenLastWriterWinsWithLoserInHistory(): void
    {
        $a = $this->admin($this->fx);
        $b = $this->admin($this->fx, 'other@example.test');
        $hash = $this->hashOf($a->get("/admin/cms/posts/edit/{$this->stem}")->body);
        $this->hashOf($b->get("/admin/cms/posts/edit/{$this->stem}")->body);

        self::assertSame(302, $a->postWithToken("/admin/cms/posts/save/{$this->stem}", $this->form(['file_hash' => $hash, 'body' => "From A.\n"]))->status);
        $lost = $b->postWithToken("/admin/cms/posts/save/{$this->stem}", $this->form(['file_hash' => $hash, 'body' => "From B.\n"]));
        self::assertSame(409, $lost->status);
        self::assertSame("From A.\n", Document::load($this->file())->body);

        $b->postWithToken("/admin/cms/posts/overwrite/{$this->stem}", $this->form(['file_hash' => $this->hashOf($lost->body), 'body' => "From B.\n"]));
        self::assertSame("From B.\n", Document::load($this->file())->body);
        $bodies = array_column($this->fx->pdo()->query("SELECT body FROM revisions WHERE path = 'posts/{$this->stem}.md' ORDER BY id")->fetchAll(), 'body');
        self::assertCount(2, $bodies);
        self::assertStringContainsString('From A.', $bodies[1], 'the losing writer stays recoverable');
    }

    public function testADoubleSubmitOfTheSameFormIsIdempotent(): void
    {
        $http = $this->admin($this->fx);
        $hash = $this->hashOf($http->get("/admin/cms/posts/edit/{$this->stem}")->body);
        $form = $this->form(['file_hash' => $hash]);
        self::assertSame(302, $http->postWithToken("/admin/cms/posts/save/{$this->stem}", $form)->status);
        $after = file_get_contents($this->file());
        $again = $http->postWithToken("/admin/cms/posts/save/{$this->stem}", $form);
        self::assertSame(302, $again->status, 'identical content is not a conflict');
        self::assertSame($after, file_get_contents($this->file()));
        self::assertSame(['save'], $this->history(), 'no duplicate snapshot');
    }

    public function testTheSaverFailsClosedWhenTheHashDiffers(): void
    {
        $this->expectException(\Kip\Cms\Admin\ConflictException::class);
        $saver = $this->fx->app()->container->make(\Kip\Cms\Admin\Saver::class);
        $saver->write("posts/{$this->stem}.md", new Document(['title' => 'X'], ''), 'a', 'save', str_repeat('0', 64));
    }
}
