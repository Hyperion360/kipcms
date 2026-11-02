<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\App;
use Kip\Cms\Site\Console;
use Kip\Cms\Site\Site;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class SiteMountTest extends TestCase
{
    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->write('posts/2026-01-01-hello.md', $this->fx->post('Hello', '2026-01-01T09:00:00Z'));
        $this->fx->reindex();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    public function testMountOnAPlainAppServesThePublicSite(): void
    {
        $app = new App($this->fx->config(false));
        Site::mount($app);
        $res = (new TestClient($app))->get('/blog/hello');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Hello', $res->body);
    }

    public function testConsoleRunsACommandWithoutExiting(): void
    {
        $config = $this->fx->config(false);
        $boot = static fn(array $c): App => new App($c);
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $this->assertSame(0, Console::run(['kip', 'cms:reindex'], $config, $boot, __FILE__, $out, $err));
        rewind($out);
        $this->assertStringContainsString('Indexed', (string) stream_get_contents($out));
        $this->assertSame(2, Console::run(['kip', 'nope'], $config, $boot, __FILE__, $out, $err));
        rewind($err);
        $this->assertStringContainsString('Usage:', (string) stream_get_contents($err));
    }
}
