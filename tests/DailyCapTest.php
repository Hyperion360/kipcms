<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Analytics;
use Kip\Cms\Members;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** The members and events tables take guest input, so each has a global cap on new rows per UTC day. */
final class DailyCapTest extends TestCase
{
    private Fixture $fx;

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

    private function rows(string $table): int
    {
        return (int) $this->fx->pdo()->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    }

    public function testEventsStopAtTheDailyCapAndResumeTheNextUtcDay(): void
    {
        $now = (int) strtotime('2026-11-01T10:00:00Z');
        $a = new Analytics($this->fx->pdo(), function () use (&$now): int { return $now; }, 3);
        $body = (string) json_encode(['name' => 'pageView', 'path' => '/blog/alpha']);
        self::assertSame([204, 204, 204, 429, 429], [$a->record($body), $a->record($body), $a->record($body), $a->record($body), $a->record($body)]);
        self::assertSame(3, $this->rows('events'));
        $now = (int) strtotime('2026-11-02T00:00:01Z');
        self::assertSame(204, $a->record($body));
        self::assertSame(4, $this->rows('events'));
    }

    public function testAnInvalidEventIsStillRejectedBeforeTheCapIsConsulted(): void
    {
        $a = new Analytics($this->fx->pdo(), fn(): int => 1_800_000_000, 0);
        self::assertSame(422, $a->record((string) json_encode(['name' => 'nope', 'path' => '/x'])));
    }

    public function testMembersStopAtTheDailyCap(): void
    {
        $now = (int) strtotime('2026-11-01T10:00:00Z');
        $m = new Members($this->fx->pdo(), function () use (&$now): int { return $now; }, 2);
        self::assertFalse($m->atCap());
        self::assertTrue($m->add('a@example.test', '', '1.1.1.1'));
        self::assertTrue($m->add('b@example.test', '', '1.1.1.1'));
        self::assertTrue($m->atCap());
        self::assertFalse($m->add('c@example.test', '', '1.1.1.1'), 'a new address past the cap is not stored');
        self::assertSame(2, $this->rows('members'));
        $now = (int) strtotime('2026-11-02T00:00:01Z');
        self::assertFalse($m->atCap());
    }

    public function testTheSignupFormAnswers429WhenTheCapIsReached(): void
    {
        $app = $this->fx->app(true, ['caps' => ['members_per_day' => 1]]);
        $http = new TestClient($app);
        self::assertSame(200, $http->post('/members/join', ['email' => 'one@example.test'])->status);
        $r = (new TestClient($app))->post('/members/join', ['email' => 'two@example.test']);
        self::assertSame(429, $r->status);
        self::assertSame(1, $this->rows('members'));
        self::assertArrayHasKey('Retry-After', $r->headers);
    }

    public function testTheEventsRouteAnswers429WhenTheCapIsReached(): void
    {
        $app = $this->fx->app(true, ['caps' => ['events_per_day' => 1]]);
        $send = fn() => (new TestClient($app))->postJson('/cms/events', ['name' => 'pageView', 'path' => '/blog/alpha'], ['sec-fetch-site' => 'same-origin']);
        $s = new \Kip\Cms\Settings($this->fx->content);
        $all = $s->all();
        $all['analytics'] = true;
        $s->write($all);
        self::assertSame(204, $send()->status);
        self::assertSame(429, $send()->status);
        self::assertSame(1, $this->rows('events'));
    }
}
