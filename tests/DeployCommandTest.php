<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\App;
use Kip\Cms\Site\Console;
use Kip\Cms\Site\Site;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class DeployCommandTest extends TestCase
{
    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->write('settings.json', '{"name":"Deploy Site","base_url":"https://example.test"}');
        $this->fx->write('authors/danilo.md', "---\nname: Danilo\n---\nAbout.\n");
        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha', '2026-10-27T09:00:00Z'));
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
    private function kip(string ...$args): array
    {
        $config = $this->fx->config();
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = Console::run(['kip', ...$args], $config, static fn(array $c): App => new App($c), __FILE__, $out, $err);
        rewind($out);
        rewind($err);
        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testDeployReindexesAndClearsTheWholePageCache(): void
    {
        $this->fx->reindex();
        $app = new App($this->fx->config());
        Site::mount($app);
        $c = new TestClient($app);
        $c->get('/blog/alpha');
        $c->get('/blog');
        self::assertSame('HIT', $c->get('/blog/alpha')->headers['X-Kip-Cache']);

        [$code, $out] = $this->kip('cms:deploy');

        self::assertSame(0, $code);
        self::assertStringContainsString('whole page cache cleared', $out);
        self::assertSame('MISS', (string) $c->get('/blog/alpha')->headers['X-Kip-Cache']);
        self::assertSame('MISS', (string) $c->get('/blog')->headers['X-Kip-Cache']);
    }

    public function testValidateTurnsContentProblemsIntoAFailingExit(): void
    {
        $this->fx->write('posts/2026-11-01-bad.md', "---\ntitle: Bad\nstatus: published\npublished_at: 2026-11-01T09:00:00Z\nauthor: nobody\n---\nBody.\n");

        [$plain] = $this->kip('cms:deploy');
        self::assertSame(0, $plain, 'without --validate, validation findings are only warnings');

        [$code, , $err] = $this->kip('cms:deploy', '--validate');
        self::assertSame(1, $code);
        self::assertStringContainsString('KIP_E_AUTHOR_UNKNOWN', $err);
    }

    public function testACleanTreeWithValidatePasses(): void
    {
        [$code, $out] = $this->kip('cms:deploy', '--validate');
        self::assertSame(0, $code);
        self::assertStringContainsString('No validation problems.', $out);
    }

    public function testAnUnreadableFileFailsTheDeploy(): void
    {
        $this->fx->write('posts/2026-11-02-broken.md', "---\ntitle: [unclosed\n---\nBody.\n");
        [$code, , $err] = $this->kip('cms:deploy');
        self::assertSame(1, $code);
        self::assertStringContainsString('2026-11-02-broken.md', $err);
    }

    public function testUnknownFlagsAreRefusedWithUsage(): void
    {
        [$code, , $err] = $this->kip('cms:deploy', '--nope');
        self::assertSame(2, $code);
        self::assertStringContainsString('cms:deploy [--validate]', $err);
    }
}
