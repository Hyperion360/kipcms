<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Admin\SettingsForm;
use Kip\Cms\Analytics;
use Kip\Cms\Settings;
use Kip\Cms\Tests\Support\AdminHelpers;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Cms\Tick;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class AnalyticsTest extends TestCase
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

    private function enable(bool $on = true): void
    {
        $s = new Settings($this->fx->content);
        $all = $s->all();
        if ($on) {
            $all['analytics'] = true;
        } else {
            unset($all['analytics']);
        }
        $s->write($all);
    }

    /** A tick before the seeded scheduled post is due, so it changes nothing but the settings state. */
    private function tick(): void
    {
        (new Tick($this->fx->pdo(), $this->fx->indexer(), $this->fx->content, \Kip\Cms\CachePurger::fromConfig($this->fx->config()), new Settings($this->fx->content), fn(): int => 1_790_000_000))->run();
    }

    /** @return list<array<string, mixed>> */
    private function events(): array
    {
        return $this->fx->pdo()->query('SELECT * FROM events ORDER BY id')->fetchAll();
    }

    /** @param array<string, mixed> $over */
    private function send(TestClient $http, array $over = []): \Kip\Http\Response
    {
        return $http->postJson('/cms/events', $over + ['name' => 'pageView', 'path' => '/blog/alpha'], ['sec-fetch-site' => 'same-origin']);
    }

    /** The one executable script on a page, ld+json excluded. */
    private function scripts(string $body): int
    {
        return preg_match_all('#<script(?![^>]*ld\+json)[^>]*>#', $body);
    }

    public function testNoScriptTagWhenOffAndTheIntakeDoesNotExist(): void
    {
        $http = new TestClient($this->fx->app());
        foreach (['/', '/blog/alpha', '/about', '/docs/guide/install', '/blog', '/search'] as $path) {
            self::assertSame(0, $this->scripts($http->get($path)->body), $path);
        }
        self::assertSame(404, $this->send($http)->status);
        self::assertSame([], $this->events());
    }

    public function testExactlyOneInlineScriptWhenOnWithNoExternalRequests(): void
    {
        $this->enable();
        $http = new TestClient($this->fx->app());
        foreach (['/', '/blog/alpha', '/about', '/docs/guide/install', '/tag/cms'] as $path) {
            $body = $http->get($path)->body;
            self::assertSame(1, $this->scripts($body), $path);
            self::assertDoesNotMatchRegularExpression('#<script[^>]+src=#', $body);
        }
        $body = $http->get('/blog/alpha')->body;
        self::assertStringNotContainsString('document.cookie', $body);
        self::assertStringNotContainsString('localStorage', $body);
        self::assertStringNotContainsString('http://', substr($body, (int) strpos($body, '(function')));
        self::assertStringContainsString("credentials: 'omit'", $body);
        self::assertStringContainsString('"/cms/events"', $body);
        self::assertSame(0, $this->scripts($http->get('/nope-nothing')->body), 'error pages never carry it');
    }

    public function testPageContextEqualsTheIndexRow(): void
    {
        $this->fx->write('posts/2026-11-01-ctx.md', $this->fx->post('Ctx <b>& "Q"</b>', '2026-11-01T09:00:00Z', "tags: [cms, seo]\ncontent_creation_method: programmatic\nseries: how-to\n", "One two three four five.\n"));
        $this->fx->reindex();
        $this->enable();
        $row = $this->fx->pdo()->query("SELECT * FROM content_index WHERE path = 'posts/2026-11-01-ctx.md'")->fetch();
        self::assertIsArray($row);
        $body = (new TestClient($this->fx->app()))->get('/blog/' . $row['slug'])->body;
        preg_match('#var ctx = (\{.*?\}), url#s', $body, $m);
        self::assertNotEmpty($m, 'context literal present');
        $ctx = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($row['title'], $ctx['title']);
        self::assertSame($row['slug'], $ctx['slug']);
        self::assertSame('/blog/' . $row['slug'], $ctx['path']);
        self::assertSame('https://example.test/blog/' . $row['slug'], $ctx['canonical']);
        self::assertSame('programmatic', $ctx['content_creation_method']);
        self::assertSame('how-to', $ctx['series']);
        self::assertSame(['cms', 'seo'], $ctx['tags']);
        self::assertSame($row['author'], $ctx['author']);
        self::assertSame(5, $ctx['word_count']);
        self::assertSame(['BlogPosting', 'BreadcrumbList'], $ctx['jsonld_types']);
        self::assertSame($row['published_at_utc'], $ctx['published_at']);
        self::assertSame($row['updated_at'], $ctx['updated_at']);
    }

    public function testHostileRowValuesCannotBreakOutOfTheScript(): void
    {
        $this->fx->write('posts/2026-11-02-evil.md', $this->fx->post('</script><img src=x onerror=alert(1)>', '2026-11-02T09:00:00Z', "series: \"';alert(2);//\"\ntags: [\"</script>\"]\n"));
        $this->fx->reindex();
        $this->enable();
        $slug = $this->fx->pdo()->query("SELECT slug FROM content_index WHERE path = 'posts/2026-11-02-evil.md'")->fetchColumn();
        $body = (new TestClient($this->fx->app()))->get('/blog/' . $slug)->body;
        $start = (int) strpos($body, '(function');
        $script = substr($body, $start, (int) strpos($body, '</script>', $start) - $start);
        self::assertStringNotContainsString('<img', $script);
        self::assertStringNotContainsString("alert(2)';", $script);
        self::assertSame(1, $this->scripts($body));
        self::assertSame(1, substr_count(substr($body, $start - 20), '</script>'), 'only the closing tag we wrote');
    }

    public function testCachedPageIsByteIdenticalForASettingsStateAndTogglingPurges(): void
    {
        $http = new TestClient($this->fx->app());
        $off1 = $http->get('/blog/alpha');
        $off2 = $http->get('/blog/alpha');
        self::assertSame('HIT', $off2->headers['X-Kip-Cache']);
        self::assertSame($off1->body, $off2->body);

        $this->enable();
        $this->tick();
        $on1 = $http->get('/blog/alpha');
        $on2 = $http->get('/blog/alpha');
        self::assertSame('MISS', $on1->headers['X-Kip-Cache'], 'the toggle purged the cached page');
        self::assertSame('HIT', $on2->headers['X-Kip-Cache']);
        self::assertSame($on1->body, $on2->body);
        self::assertNotSame($off1->body, $on1->body);

        $this->enable(false);
        $this->tick();
        self::assertSame($off1->body, $http->get('/blog/alpha')->body, 'back to the exact bytes of the off state');
    }

    public function testTheSettingsScreenTogglesItAndPurgesTheCache(): void
    {
        $admin = $this->admin($this->fx);
        $http = new TestClient($this->fx->app());
        $http->get('/blog/alpha');
        self::assertSame('HIT', $http->get('/blog/alpha')->headers['X-Kip-Cache']);
        self::assertStringContainsString('name="analytics"', $admin->get('/admin/cms/settings')->body);
        $post = ['name' => 'Demo Site', 'base_url' => 'https://example.test', 'org_type' => 'Organization', 'timezone' => 'UTC', 'analytics' => '1'];
        $r = $admin->postWithToken('/admin/cms/settings/save', $post);
        self::assertSame(302, $r->status);
        self::assertTrue((new Settings($this->fx->content))->analytics());
        self::assertStringContainsString('checked', $admin->get('/admin/cms/settings')->body);
        $page = $http->get('/blog/alpha');
        self::assertSame('MISS', $page->headers['X-Kip-Cache']);
        self::assertSame(1, $this->scripts($page->body));
        $admin->postWithToken('/admin/cms/settings/save', ['analytics' => '0'] + $post);
        self::assertFalse((new Settings($this->fx->content))->analytics());
        self::assertArrayNotHasKey('analytics', (new Settings($this->fx->content))->all());
    }

    public function testSettingsFormValidatesTheToggle(): void
    {
        $base = array_fill_keys(SettingsForm::FIELDS, '') + [];
        $base = ['name' => 'N', 'base_url' => 'https://a.test', 'org_type' => 'Organization', 'timezone' => 'UTC'] + $base;
        [, $errors] = SettingsForm::apply([], ['analytics' => 'yes'] + $base);
        self::assertSame(['Analytics must be switched on or off.'], $errors);
        [$out] = SettingsForm::apply([], ['analytics' => '1'] + $base);
        self::assertTrue($out['analytics']);
        [$out] = SettingsForm::apply(['analytics' => true], ['analytics' => '0'] + $base);
        self::assertArrayNotHasKey('analytics', $out);
    }

    public function testPayloadsAreStoredWithoutTheVisitorsAddress(): void
    {
        $this->enable();
        $http = new TestClient($this->fx->app());
        self::assertSame(204, $this->send($http, ['context' => ['title' => 'Alpha', 'tags' => ['cms'], 'word_count' => 12]])->status);
        self::assertSame(204, $this->send($http, ['name' => 'pageScroll', 'scroll' => 50])->status);
        self::assertSame(204, $this->send($http, ['name' => 'componentImpression', 'component' => 'cta-box'])->status);
        self::assertSame(204, $this->send($http, ['name' => 'componentAction', 'component' => 'cta-box', 'action' => 'join-click'])->status);
        $rows = $this->events();
        self::assertCount(4, $rows);
        self::assertSame(['pageView', 'pageScroll', 'componentImpression', 'componentAction'], array_column($rows, 'name'));
        self::assertSame('/blog/alpha', $rows[0]['path']);
        self::assertSame(['title' => 'Alpha', 'tags' => ['cms'], 'word_count' => 12], json_decode((string) $rows[0]['context'], true));
        self::assertSame(50, (int) $rows[1]['scroll_pct']);
        self::assertSame('cta-box', $rows[2]['component']);
        self::assertSame('join-click', $rows[3]['action_id']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $rows[0]['ts']);
        foreach ($rows as $row) {
            self::assertNotContains('127.0.0.1', $row);
        }
    }

    /** @return array<string, array{0: array<string, mixed>|string, 1: int}> */
    public static function hostile(): array
    {
        return [
            'unknown event' => [['name' => 'pageExplode', 'path' => '/x'], 422],
            'name not a string' => [['name' => ['pageView'], 'path' => '/x'], 422],
            'missing path' => [['name' => 'pageView'], 422],
            'external path' => [['name' => 'pageView', 'path' => 'https://evil.test/x'], 422],
            'protocol relative' => [['name' => 'pageView', 'path' => '//evil.test/x'], 422],
            'script in path' => [['name' => 'pageView', 'path' => '/<script>alert(1)</script>'], 422],
            'extra key' => [['name' => 'pageView', 'path' => '/x', 'ip' => '1.2.3.4'], 422],
            'scroll out of range' => [['name' => 'pageScroll', 'path' => '/x', 'scroll' => 101], 422],
            'scroll as text' => [['name' => 'pageScroll', 'path' => '/x', 'scroll' => '50'], 422],
            'scroll missing' => [['name' => 'pageScroll', 'path' => '/x'], 422],
            'scroll on a view' => [['name' => 'pageView', 'path' => '/x', 'scroll' => 5], 422],
            'impression needs component' => [['name' => 'componentImpression', 'path' => '/x'], 422],
            'action needs id' => [['name' => 'componentAction', 'path' => '/x'], 422],
            'component with markup' => [['name' => 'componentImpression', 'path' => '/x', 'component' => '<b>'], 422],
            'component with trailing newline' => [['name' => 'componentImpression', 'path' => '/x', 'component' => "hero\n"], 422],
            'action with trailing newline' => [['name' => 'componentAction', 'path' => '/x', 'component' => 'hero', 'action' => "go\n"], 422],
            'component too long' => [['name' => 'componentImpression', 'path' => '/x', 'component' => str_repeat('a', 65)], 422],
            'context unknown key' => [['name' => 'pageView', 'path' => '/x', 'context' => ['evil' => 'x']], 422],
            'context wrong type' => [['name' => 'pageView', 'path' => '/x', 'context' => ['title' => ['x']]], 422],
            'context list' => [['name' => 'pageView', 'path' => '/x', 'context' => ['tags' => [['x']]]], 422],
            'context too many tags' => [['name' => 'pageView', 'path' => '/x', 'context' => ['tags' => array_fill(0, 51, 't')]], 422],
            'context long text' => [['name' => 'pageView', 'path' => '/x', 'context' => ['title' => str_repeat('a', 301)]], 422],
            'not json' => ['not json at all', 400],
            'json list' => ['["pageView"]', 400],
            'json scalar' => ['"pageView"', 400],
            'empty body' => ['', 400],
            'too big' => [['name' => 'pageView', 'path' => '/x', 'context' => ['title' => str_repeat('a', 5000)]], 413],
        ];
    }

    /** @param array<string, mixed>|string $payload */
    #[\PHPUnit\Framework\Attributes\DataProvider('hostile')]
    public function testHostilePayloadsAreRejectedAndStoreNothing(array|string $payload, int $status): void
    {
        $this->enable();
        $r = (new TestClient($this->fx->app()))->postJson('/cms/events', $payload, ['sec-fetch-site' => 'same-origin']);
        self::assertSame($status, $r->status);
        self::assertSame([], $this->events());
    }

    public function testACrossSiteSubmissionIsRejected(): void
    {
        $this->enable();
        $http = new TestClient($this->fx->app());
        self::assertSame(403, $http->postJson('/cms/events', ['name' => 'pageView', 'path' => '/x'], ['sec-fetch-site' => 'cross-site'])->status);
        self::assertSame(403, $http->postJson('/cms/events', ['name' => 'pageView', 'path' => '/x'], ['origin' => 'https://evil.test', 'host' => 'example.test'])->status);
        self::assertSame([], $this->events());
        self::assertSame(405, $http->get('/cms/events')->status);
    }

    public function testTheRateLimitTrips(): void
    {
        $this->enable();
        $http = new TestClient($this->fx->app(true, ['rate_limit' => ['cms' => ['max' => 3, 'window' => 3600]]]));
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(204, $this->send($http)->status);
        }
        $r = $this->send($http);
        self::assertSame(429, $r->status);
        self::assertGreaterThan(0, (int) $r->headers['Retry-After']);
        self::assertCount(3, $this->events());
    }

    public function testTheDemoConfigShipsALimitOnTheIntake(): void
    {
        $config = require dirname(__DIR__) . '/demo/config.php';
        self::assertArrayHasKey('cms', $config['rate_limit']);
    }

    public function testEventsOlderThanOneHundredEightyDaysArePrunedByTheTick(): void
    {
        $this->enable();
        $now = $this->fx->clock;
        $ins = $this->fx->pdo()->prepare("INSERT INTO events (ts, name, path) VALUES (?, 'pageView', '/x')");
        foreach ([$now - 181 * 86400, $now - 179 * 86400, $now] as $ts) {
            $ins->execute([gmdate('Y-m-d\TH:i:s\Z', $ts)]);
        }
        $report = (new Tick($this->fx->pdo(), $this->fx->indexer(), $this->fx->content, \Kip\Cms\CachePurger::none(), new Settings($this->fx->content), fn(): int => $now))->run();
        self::assertSame(1, $report->eventsPruned);
        self::assertCount(2, $this->events());
    }

    public function testEverythingStillRendersWithoutTheScript(): void
    {
        $plain = new TestClient($this->fx->app());
        $off = $plain->get('/blog/alpha')->body;
        $this->enable();
        $on = (new TestClient($this->fx->app()))->get('/blog/alpha')->body;
        $stripped = (string) preg_replace('#  <script>\n.*?  </script>\n#s', '', $on);
        self::assertSame($off, $stripped, 'the beacon is the only difference between off and on');
    }
}
