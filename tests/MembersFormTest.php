<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Tests\Support\AdminHelpers;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class MembersFormTest extends TestCase
{
    use AdminHelpers;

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

    /** @return list<array<string, mixed>> */
    private function members(): array
    {
        return $this->fx->pdo()->query('SELECT * FROM members ORDER BY email')->fetchAll();
    }

    /** @param array<string, string> $over */
    private function join(TestClient $http, string $email, array $over = []): \Kip\Http\Response
    {
        return $http->post('/members/join', ['email' => $email] + $over);
    }

    public function testAValidEmailIsStoredOnceWhateverTheCaseOrRepeats(): void
    {
        $http = new TestClient($this->fx->app());
        $r = $this->join($http, '  Reader@Example.TEST ', ['source' => '/blog/alpha']);
        self::assertSame(200, $r->status);
        self::assertStringContainsString('Thanks', $r->body);
        $this->join($http, 'reader@example.test');
        $this->join($http, 'READER@example.test');
        $rows = $this->members();
        self::assertCount(1, $rows);
        self::assertSame('reader@example.test', $rows[0]['email']);
        self::assertSame('/blog/alpha', $rows[0]['source']);
        self::assertSame('127.0.0.1', $rows[0]['ip']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $rows[0]['created_at']);
    }

    public function testTheSecondSignupLooksTheSameAsTheFirst(): void
    {
        $http = new TestClient($this->fx->app());
        $a = $this->join($http, 'same@example.test');
        $b = $this->join($http, 'same@example.test');
        self::assertSame($a->status, $b->status);
        self::assertSame($a->body, $b->body, 'a repeat must not reveal that the address is already on the list');
    }

    /** @return array<string, array{string}> */
    public static function badEmails(): array
    {
        return [
            'empty' => [''], 'blank' => ['   '], 'no at' => ['nobody'], 'no domain' => ['a@'], 'spaces' => ['a b@example.test'],
            'two addresses' => ['a@example.test, b@example.test'], 'header injection' => ["a@example.test\r\nBcc: x@example.test"],
            'too long' => [str_repeat('a', 250) . '@example.test'],
        ];
    }

    /** @dataProvider badEmails */
    #[\PHPUnit\Framework\Attributes\DataProvider('badEmails')]
    public function testAnInvalidEmailIs422AndStoresNothing(string $email): void
    {
        $r = $this->join(new TestClient($this->fx->app()), $email);
        self::assertSame(422, $r->status);
        self::assertStringContainsString('valid email', $r->body);
        self::assertSame([], $this->members());
    }

    public function testTheEchoedEmailIsEscaped(): void
    {
        $r = $this->join(new TestClient($this->fx->app()), '"><script>alert(1)</script>@x');
        self::assertSame(422, $r->status);
        self::assertStringNotContainsString('<script>alert', $r->body);
    }

    public function testACrossSiteSubmissionIsRejected(): void
    {
        $http = new TestClient($this->fx->app());
        $r = $http->post('/members/join', ['email' => 'evil@example.test'], ['sec-fetch-site' => 'cross-site']);
        self::assertSame(403, $r->status);
        $r = $http->post('/members/join', ['email' => 'evil@example.test'], ['origin' => 'https://evil.test', 'host' => 'example.test']);
        self::assertSame(403, $r->status);
        self::assertSame([], $this->members());
        $ok = $http->post('/members/join', ['email' => 'good@example.test'], ['sec-fetch-site' => 'same-origin']);
        self::assertSame(200, $ok->status);
    }

    public function testTheRateLimitTripsAfterTheConfiguredAttempts(): void
    {
        $http = new TestClient($this->fx->app(true, ['rate_limit' => ['members' => ['max' => 3, 'window' => 3600]]]));
        foreach (['a', 'b', 'c'] as $n) {
            self::assertSame(200, $this->join($http, "$n@example.test")->status);
        }
        $r = $this->join($http, 'd@example.test');
        self::assertSame(429, $r->status);
        self::assertGreaterThan(0, (int) $r->headers['Retry-After']);
        self::assertCount(3, $this->members());
    }

    public function testTheDemoConfigShipsALimitOnTheForm(): void
    {
        $config = require dirname(__DIR__) . '/demo/config.php';
        self::assertArrayHasKey('members', $config['rate_limit']);
    }

    public function testPostPagesCarryAFormThatIsSafeToCache(): void
    {
        $http = new TestClient($this->fx->app());
        $body = $http->get('/blog/alpha')->body;
        self::assertMatchesRegularExpression('~<form[^>]+method="post"[^>]+action="/members/join"~', $body);
        self::assertStringContainsString('type="email"', $body);
        self::assertStringContainsString('name="source" value="/blog/alpha"', $body);
        self::assertStringNotContainsString('_token', $body, 'a per-visitor token must never sit in a page every visitor shares');
        self::assertSame(0, substr_count($body, '<script') - 1, 'no script besides JSON-LD');
        self::assertSame(405, $http->get('/members/join')->status);
    }

    public function testCapturesShowUpInTheAdminList(): void
    {
        $this->join(new TestClient($this->fx->app()), 'listed@example.test');
        $list = $this->admin($this->fx)->get('/admin/cms/members');
        self::assertStringContainsString('listed@example.test', $list->body);
    }

    public function testNothingIsSent(): void
    {
        foreach (glob(dirname(__DIR__) . '/src/Members.php') ?: [] as $file) {
            self::assertStringNotContainsString('mail(', (string) file_get_contents($file));
            self::assertStringNotContainsString('Mailer', (string) file_get_contents($file));
        }
    }
}
