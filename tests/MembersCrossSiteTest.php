<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Exporter;
use Kip\Cms\Export\LocalDestination;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** The members form on a static domain: strict by default, one explicit opt-in route when the owner wants it. */
final class MembersCrossSiteTest extends TestCase
{
    private const ROUTE = '/members/join-from-static';
    private const CROSS = ['sec-fetch-site' => 'cross-site'];

    private Fixture $fx;
    private string $out;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
        $this->out = $this->fx->root . '/dist';
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function members(): int
    {
        return (int) $this->fx->pdo()->query('SELECT COUNT(*) FROM members')->fetchColumn();
    }

    public function testTheCrossSiteRouteDoesNotExistUnlessTheOwnerTurnsItOn(): void
    {
        $r = (new TestClient($this->fx->app()))->post(self::ROUTE, ['email' => 'a@example.test'], self::CROSS);
        self::assertContains($r->status, [403, 404, 405], 'no such route, so the public catch-all refuses it (403 is the framework refusing a cross-site POST to any unmarked route)');
        self::assertSame(0, $this->members());
    }

    public function testWhenOnlyThatRouteAcceptsACrossSitePostAndTheStrictRouteStillRefuses(): void
    {
        $app = $this->fx->app(true, ['members_cross_site' => true]);
        $ok = (new TestClient($app))->post(self::ROUTE, ['email' => 'a@example.test'], self::CROSS);
        self::assertSame(200, $ok->status);
        self::assertStringContainsString('Thanks', $ok->body);
        self::assertSame(1, $this->members());
        self::assertSame(403, (new TestClient($app))->post('/members/join', ['email' => 'b@example.test'], self::CROSS)->status);
        self::assertSame(405, (new TestClient($app))->get(self::ROUTE)->status);
        self::assertSame(1, $this->members());
    }

    public function testTheCrossSiteRouteSharesTheMembersRateLimitAndTheDailyCap(): void
    {
        $app = $this->fx->app(true, ['members_cross_site' => true, 'rate_limit' => ['members' => ['max' => 2, 'window' => 3600]], 'caps' => ['members_per_day' => 100]]);
        $http = new TestClient($app);
        self::assertSame(200, $http->post(self::ROUTE, ['email' => 'a@example.test'], self::CROSS)->status);
        self::assertSame(200, $http->post('/members/join', ['email' => 'b@example.test'])->status);
        self::assertSame(429, $http->post(self::ROUTE, ['email' => 'c@example.test'], self::CROSS)->status, 'one bucket for the whole /members prefix');

        $capped = $this->fx->app(true, ['members_cross_site' => true, 'caps' => ['members_per_day' => 2]]);
        self::assertSame(429, (new TestClient($capped))->post(self::ROUTE, ['email' => 'd@example.test'], self::CROSS)->status);
        self::assertSame(2, $this->members());
    }

    public function testTheExportPointsTheFormAtTheCrossSiteRouteOnlyWhenItIsOn(): void
    {
        $off = Exporter::fromApp($this->fx->app(), 'https://origin.example.com');
        $off->build(new LocalDestination($this->out));
        self::assertStringContainsString('action="https://origin.example.com/members/join"', (string) file_get_contents($this->out . '/blog/alpha/index.html'));

        $on = Exporter::fromApp($this->fx->app(true, ['members_cross_site' => true]), 'https://origin.example.com');
        $on->build(new LocalDestination($this->out));
        $html = (string) file_get_contents($this->out . '/blog/alpha/index.html');
        self::assertStringContainsString('action="https://origin.example.com' . self::ROUTE . '"', $html);
        self::assertStringNotContainsString('action="/members/join"', $html);
    }
}
