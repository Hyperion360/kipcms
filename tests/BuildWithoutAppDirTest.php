<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Site\Cli;
use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

/** A host with no app/ folder builds the static site with --out alone. */
final class BuildWithoutAppDirTest extends TestCase
{
    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $config = $this->fx->config(false);
        unset($config['app_dir'], $config['media_mover']);
        file_put_contents($this->fx->root . '/config.php', '<?php return ' . var_export($config, true) . ';');
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function kipcms(string ...$args): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = Cli::run(['kipcms', ...$args], $this->fx->root, __FILE__, null, $out, $err);
        rewind($out);
        rewind($err);
        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testBuildWithOutAndNoAppDirWritesTheSite(): void
    {
        self::assertSame(0, $this->kipcms('cms:reindex')[0]);
        $dist = $this->fx->root . '/dist';
        [$code, $out, $err] = $this->kipcms('cms:build', '--out=' . $dist);
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('Built ', $out);
        self::assertFileExists($dist . '/blog/alpha/index.html');
        self::assertFileExists($dist . '/assets/kipcms.css', 'the theme stylesheet ships without any public folder');
    }

    public function testBuildWithNeitherOutNorAppDirSaysWhatToPass(): void
    {
        self::assertSame(0, $this->kipcms('cms:reindex')[0]);
        [$code, , $err] = $this->kipcms('cms:build');
        self::assertSame(2, $code);
        self::assertStringContainsString('--out=DIR', $err);
        self::assertStringContainsString('public_dir', $err, 'the message also names the assets setting');
    }
}
