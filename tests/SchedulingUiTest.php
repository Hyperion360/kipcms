<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\CachePurger;
use Kip\Cms\Document;
use Kip\Cms\Indexer;
use Kip\Cms\Settings;
use Kip\Cms\Tests\Support\AdminHelpers;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Cms\Tick;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class SchedulingUiTest extends TestCase
{
    use AdminHelpers;

    private Fixture $fx;
    private TestClient $http;
    private string $stem;
    private string $file;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->write('authors/jane.md', "---\nname: Jane Doe\n---\n");
        $this->fx->reindex();
        $this->http = $this->admin($this->fx);
        $this->stem = $this->stemOf($this->http->postWithToken('/admin/cms/posts/create', ['title' => 'Hello World']));
        $this->file = $this->fx->content . "/posts/{$this->stem}.md";
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function schedule(string $when, array $over = []): \Kip\Http\Response
    {
        return $this->http->postWithToken("/admin/cms/posts/schedule/{$this->stem}", $this->form($over) + ['scheduled_for' => $when]);
    }

    /** The Tick runs on a stubbed clock; its indexer keeps the real one, as in production. */
    private function tickAt(int $unix): void
    {
        $tick = new Tick($this->fx->pdo(), new Indexer($this->fx->pdo(), $this->fx->content), $this->fx->content, CachePurger::fromConfig($this->fx->config()), new Settings($this->fx->content), fn(): int => $unix);
        $tick->run();
    }

    private function public(): \Kip\Http\Response
    {
        return (new TestClient($this->fx->app()))->get('/blog/hello-world');
    }

    public function testAScheduledPostIs404BeforeItsTimeAndLiveAfterATick(): void
    {
        $r = $this->schedule('2030-06-01T09:00');
        self::assertSame(302, $r->status);
        $doc = Document::load($this->file);
        self::assertSame('scheduled', $doc->meta['status']);
        self::assertSame('2030-06-01T09:00:00+00:00', $doc->meta['published_at']);

        // Warm any cache entry first, then tick before the due time: still hidden.
        self::assertSame(404, $this->public()->status);
        $this->tickAt(strtotime('2030-06-01T08:59:00Z'));
        self::assertSame(404, $this->public()->status);
        self::assertSame('scheduled', Document::load($this->file)->meta['status']);

        $this->tickAt(strtotime('2030-06-01T09:01:00Z'));
        self::assertSame('published', Document::load($this->file)->meta['status']);
        $live = $this->public();
        self::assertSame(200, $live->status);
        self::assertStringContainsString('Hello World', $live->body);
    }

    public function testTheListShowsAScheduledSectionWithTheDueTime(): void
    {
        $this->schedule('2030-06-01 09:30');
        $list = $this->http->get('/admin/cms/posts');
        self::assertStringContainsString('<h2 id="scheduled-h">Scheduled</h2>', $list->body);
        self::assertStringContainsString('Due 2030-06-01T09:30:00+00:00', $list->body);
        self::assertStringContainsString('Scheduled (1)', $list->body);
        // And the edit screen says when it goes live.
        self::assertStringContainsString('Goes live 2030-06-01T09:30:00+00:00', $this->http->get("/admin/cms/posts/edit/{$this->stem}")->body);
    }

    public function testNoScheduledSectionWhenNothingIsScheduled(): void
    {
        self::assertStringNotContainsString('scheduled-h', $this->http->get('/admin/cms/posts')->body);
    }

    public function testASiteTimezoneShiftsTheDueTime(): void
    {
        $this->fx->write('settings.json', '{"name":"S","base_url":"https://example.test","timezone":"America/New_York"}');
        $this->schedule('2030-06-01T09:00');
        self::assertSame('2030-06-01T09:00:00-04:00', Document::load($this->file)->meta['published_at']);
    }

    public function testAPastOrMissingOrMalformedTimeIsRefusedAndWritesNothing(): void
    {
        $before = (string) file_get_contents($this->file);
        $past = $this->schedule('2001-01-01T09:00');
        self::assertSame(422, $past->status);
        self::assertStringContainsString('KIP_E_PUBLISHED_AT_PAST', $past->body);
        foreach (['', 'tomorrow', '2030-02-31T09:00', '2030-06-01'] as $bad) {
            $r = $this->schedule($bad);
            self::assertSame(422, $r->status, $bad);
            self::assertStringContainsString('KIP_E_PUBLISHED_AT', $r->body, $bad);
        }
        self::assertSame($before, file_get_contents($this->file));
    }

    public function testSchedulingRunsTheFullGate(): void
    {
        $r = $this->schedule('2030-06-01T09:00', ['summary' => '', 'author' => '']);
        self::assertSame(422, $r->status);
        self::assertStringContainsString('KIP_E_SUMMARY_REQUIRED', $r->body);
        self::assertStringContainsString('KIP_E_AUTHOR_REQUIRED', $r->body);
        self::assertSame('draft', Document::load($this->file)->meta['status']);
    }

    public function testUnpublishTurnsALivePostBackIntoAHiddenDraft(): void
    {
        $this->http->postWithToken("/admin/cms/posts/publish/{$this->stem}", $this->form());
        self::assertSame(200, $this->public()->status);

        $r = $this->http->postWithToken("/admin/cms/posts/unpublish/{$this->stem}");
        self::assertSame(302, $r->status);
        self::assertSame('draft', Document::load($this->file)->meta['status']);
        self::assertSame(404, $this->public()->status);
        self::assertStringContainsString('Unpublished.', $this->follow($this->http, $r)->body);
        // The earlier text is in history, so the change is visible and reversible.
        self::assertGreaterThanOrEqual(1, (int) $this->fx->pdo()->query("SELECT COUNT(*) FROM revisions WHERE path = 'posts/{$this->stem}.md'")->fetchColumn());
        // Publishing again works and keeps the original publish date.
        $at = Document::load($this->file)->meta['published_at'];
        $this->http->postWithToken("/admin/cms/posts/publish/{$this->stem}", $this->form());
        self::assertSame($at, Document::load($this->file)->meta['published_at']);
        self::assertSame(200, $this->public()->status);
    }

    public function testAScheduledPostCanBeUnscheduledAndPublishedNow(): void
    {
        $this->schedule('2030-06-01T09:00');
        $this->http->postWithToken("/admin/cms/posts/unpublish/{$this->stem}");
        self::assertSame('draft', Document::load($this->file)->meta['status']);
        $this->schedule('2030-06-02T09:00');
        $this->http->postWithToken("/admin/cms/posts/publish/{$this->stem}", $this->form());
        $doc = Document::load($this->file);
        self::assertSame('published', $doc->meta['status']);
        self::assertSame(200, $this->public()->status);
    }

    public function testADueButUnflippedScheduledPostCanStillBeSaved(): void
    {
        $this->schedule('2030-06-01T09:00');
        // The time has passed but no tick has run yet.
        $raw = (string) file_get_contents($this->file);
        file_put_contents($this->file, str_replace('2030-06-01T09:00:00+00:00', '2020-06-01T09:00:00+00:00', $raw));
        $this->fx->reindex();
        $r = $this->http->postWithToken("/admin/cms/posts/save/{$this->stem}", $this->form(['body' => "Edited while due.\n"]) + ['file_hash' => Document::load($this->file)->hash()]);
        self::assertSame(302, $r->status, $r->body);
        self::assertSame("Edited while due.\n", Document::load($this->file)->body);
        self::assertSame('scheduled', Document::load($this->file)->meta['status']);
    }

    public function testChangingTheTimeToAnotherPastValueIsStillRefused(): void
    {
        $this->schedule('2030-06-01T09:00');
        $r = $this->schedule('2020-06-01T09:00');
        self::assertSame(422, $r->status);
        self::assertStringContainsString('KIP_E_PUBLISHED_AT_PAST', $r->body);
    }
}
