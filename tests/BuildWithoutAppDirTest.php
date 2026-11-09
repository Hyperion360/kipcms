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

    /** The installed command reads the config from --config, so its build workers must be handed the same file. */
    public function testWorkersReadTheConfigFileGivenOnTheCommandLineFromAnyDirectory(): void
    {
        self::assertSame(0, $this->kipcms('cms:reindex')[0]);
        $run = function (string $jobs, string $dist): string {
            $cmd = 'cd / && ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/kipcms')
                . ' --config=' . escapeshellarg($this->fx->root . '/config.php') . ' cms:build --jobs=' . $jobs . ' --out=' . escapeshellarg($dist) . ' 2>&1';
            exec('env -u KIP_CONFIG ' . $cmd, $lines, $code);
            self::assertSame(0, $code, implode("\n", $lines));
            return implode("\n", $lines);
        };
        $one = $this->fx->root . '/one';
        $many = $this->fx->root . '/many';
        $run('1', $one);
        $run('auto', $many);
        $snapshot = static function (string $dir): array {
            $files = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                $files[substr($f->getPathname(), strlen($dir) + 1)] = (string) file_get_contents($f->getPathname());
            }
            ksort($files);
            return $files;
        };
        self::assertFileExists($many . '/blog/alpha/index.html');
        self::assertSame($snapshot($one), $snapshot($many));
    }
}
