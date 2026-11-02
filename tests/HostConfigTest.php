<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\App;
use Kip\Cms\Settings;
use Kip\Cms\Site\Site;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** The host app's config wins over content/settings.json; settings.json fills the gaps. */
final class HostConfigTest extends TestCase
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

    /** @param array<string, mixed> $cms */
    private function client(array $cms): TestClient
    {
        $app = new App($this->fx->config(false, $cms === [] ? [] : ['cms' => $cms]));
        Site::mount($app);
        return new TestClient($app);
    }

    public function testHostValuesWinEverywhereTheSiteReadsThem(): void
    {
        $c = $this->client(['base_url' => 'https://host.example/', 'name' => 'Host Name', 'language' => 'fr-CA', 'timezone' => 'America/Toronto']);

        $post = $c->get('/blog/alpha')->body;
        self::assertStringContainsString('<html lang="fr-CA">', $post);
        self::assertStringContainsString('<link rel="canonical" href="https://host.example/blog/alpha">', $post);
        self::assertStringContainsString('<title>Alpha | Host Name</title>', $post);
        self::assertStringContainsString('<loc>https://host.example/blog/alpha</loc>', $c->get('/sitemap.xml')->body);
        self::assertStringContainsString('<title>Host Name</title>', $c->get('/rss.xml')->body);
        self::assertStringNotContainsString('example.test', $c->get('/sitemap.xml')->body);
    }

    public function testSettingsJsonIsTheFallbackWhenTheHostSaysNothing(): void
    {
        $c = $this->client(['language' => 'de']);

        $post = $c->get('/blog/alpha')->body;
        self::assertStringContainsString('<html lang="de">', $post);
        self::assertStringContainsString('href="https://example.test/blog/alpha"', $post);
        self::assertStringContainsString('| Demo Site</title>', $post);
    }

    public function testDefaultsHoldWithNoHostConfigAtAll(): void
    {
        $s = Settings::fromConfig($this->fx->config(false));
        self::assertSame('https://example.test', $s->baseUrl());
        self::assertSame('en', $s->language());
        self::assertSame('UTC', $s->timezone());
        self::assertSame([], $s->overridden());
        self::assertStringContainsString('<html lang="en">', $this->client([])->get('/blog/alpha')->body);
    }

    public function testBlankOrInvalidHostValuesAreIgnored(): void
    {
        $s = Settings::fromConfig($this->fx->config(false, ['cms' => ['base_url' => '', 'name' => 5, 'language' => 'not a tag']]));
        self::assertSame('https://example.test', $s->baseUrl());
        self::assertSame('Demo Site', $s->name());
        self::assertSame('en', $s->language());
    }

    public function testChangingAHostValueChangesTheHashSoTheTickPurgesTheCache(): void
    {
        $a = Settings::fromConfig($this->fx->config(false))->hash();
        $b = Settings::fromConfig($this->fx->config(false, ['cms' => ['name' => 'Other']]))->hash();
        $c = Settings::fromConfig($this->fx->config(false, ['cms' => ['name' => 'Other']]))->hash();
        self::assertNotSame($a, $b);
        self::assertSame($b, $c);
    }
}
