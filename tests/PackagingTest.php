<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Site\Cli;
use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

/** What a host app gets from `composer require kip/cms`: a runnable command, no demo, honest requirements. */
final class PackagingTest extends TestCase
{
    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->write('authors/danilo.md', "---\nname: Danilo\n---\nAbout.\n");
        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha', '2026-10-27T09:00:00Z'));
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testThePackageShipsAnExecutableCommand(): void
    {
        $m = $this->manifest();
        self::assertSame(['bin/kipcms'], $m['bin']);
        self::assertFileExists(dirname(__DIR__) . '/bin/kipcms');
        self::assertTrue(is_executable(dirname(__DIR__) . '/bin/kipcms'));
        self::assertStringStartsWith('#!/usr/bin/env php', (string) file_get_contents(dirname(__DIR__) . '/bin/kipcms'));
    }

    public function testTheManifestDoesNotPullInTheDemoOrTestsAtRuntime(): void
    {
        $m = $this->manifest();
        self::assertSame(['Kip\\Cms\\' => 'src/'], $m['autoload']['psr-4']);
        self::assertArrayNotHasKey('Kip\\Cms\\Tests\\', $m['autoload']['psr-4']);
        self::assertSame(['php', 'ext-pdo', 'ext-pdo_sqlite', 'kip/framework'], array_keys($m['require']));
        self::assertSame('dev-feat/route-table', $m['require']['kip/framework'], 'update to ^0.7 once the route table is released');
        $attrs = (string) file_get_contents(dirname(__DIR__) . '/.gitattributes');
        foreach (['/demo', '/tests'] as $dir) {
            self::assertStringContainsString($dir . ' export-ignore', $attrs);
        }
    }

    public function testTheDemoPointsAtNoPathOutsideThisRepo(): void
    {
        $demo = (string) file_get_contents(dirname(__DIR__) . '/demo/composer.json');
        self::assertStringNotContainsString('MVC-Lite', $demo);
        self::assertStringNotContainsString('../../', $demo);
        self::assertStringNotContainsString('MVC-Lite', (string) file_get_contents(dirname(__DIR__) . '/README.md'));
    }

    public function testTheFrameworkRequirementIsDocumentedWithTheRepositoryEntry(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__) . '/docs/integration.md');
        self::assertStringContainsString('dev-feat/route-table', $doc);
        self::assertStringContainsString('"url": "https://github.com/Hyperion360/kip.git"', $doc);
        self::assertStringContainsString('^0.7', $doc);
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function cli(array $args, ?string $env = null, ?string $cwd = null): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = Cli::run(['kipcms', ...$args], $cwd ?? $this->fx->root, '/x/bin/kipcms', $env, $out, $err);
        rewind($out);
        rewind($err);
        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    /** @return array<string, mixed> the fixture config without the closure, so var_export can write it */
    private function plainConfig(): array
    {
        $c = $this->fx->config(false);
        unset($c['media_mover'], $c['app_dir']);
        return $c;
    }

    private function writeConfig(string $name = 'config.php'): string
    {
        $path = $this->fx->root . '/' . $name;
        file_put_contents($path, '<?php return ' . var_export($this->plainConfig(), true) . ';');
        return $path;
    }

    public function testTheCommandFindsConfigPhpInTheWorkingDirectory(): void
    {
        $this->writeConfig();
        [$code, $out] = $this->cli(['cms:reindex']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Indexed', $out);
    }

    public function testTheConfigFlagAndTheEnvVariableOverrideTheDefault(): void
    {
        $this->writeConfig('elsewhere.php');
        [$none, , $err] = $this->cli(['cms:reindex']);
        self::assertSame(2, $none);
        self::assertStringContainsString('--config=PATH', $err);
        self::assertStringContainsString('KIP_CONFIG', $err);

        self::assertSame(0, $this->cli(['cms:reindex', '--config=elsewhere.php'])[0], 'a relative path is read from the working directory');
        self::assertSame(0, $this->cli(['--config=' . $this->fx->root . '/elsewhere.php', 'cms:reindex'])[0]);
        self::assertSame(0, $this->cli(['cms:reindex'], $this->fx->root . '/elsewhere.php')[0]);
    }

    public function testAConfigThatDoesNotReturnAnArrayIsRefused(): void
    {
        file_put_contents($this->fx->root . '/config.php', '<?php return 5;');
        [$code, , $err] = $this->cli(['cms:reindex']);
        self::assertSame(2, $code);
        self::assertStringContainsString('must return an array', $err);
    }

    public function testTheMountOptionsInTheConfigReachTheCommands(): void
    {
        $cfg = $this->plainConfig() + ['cms' => ['prefix' => '/help']];
        file_put_contents($this->fx->root . '/config.php', '<?php return ' . var_export($cfg, true) . ';');
        $this->fx->reindex();
        $out = $this->fx->root . '/dist';
        [$code] = $this->cli(['cms:build', '--out=' . $out]);
        self::assertSame(0, $code);
        self::assertFileExists($out . '/help/blog/alpha/index.html');
    }

    public function testAHostWithoutAnAppDirGetsAMessageNotAnUndefinedKey(): void
    {
        $this->writeConfig();
        $this->fx->reindex();
        [$code, , $err] = $this->cli(['cms:build']);
        self::assertSame(2, $code);
        self::assertStringContainsString('--out=DIR', $err);
        [$code, , $err] = $this->cli(['schedule:run']);
        self::assertSame(2, $code);
        self::assertStringContainsString('app_dir', $err);
    }
}
