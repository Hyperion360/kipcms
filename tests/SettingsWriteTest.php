<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsWriteTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kip-settings-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testWriteReplacesTheFileAtomicallyAndLeavesNoTempFiles(): void
    {
        $s = new Settings($this->dir);
        $s->write(['name' => 'One']);
        $s->write(['name' => 'Two', 'timezone' => 'UTC']);
        self::assertSame('Two', $s->name());
        self::assertSame([], glob($this->dir . '/.settings.json.tmp.*'));
    }

    public function testWriteWaitsForTheSharedSaveLock(): void
    {
        $lock = fopen(\Kip\Cms\Locks::file('kip-save.lock', $this->dir), 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        $cmd = [PHP_BINARY, __DIR__ . '/fixtures/settings_worker.php', dirname(__DIR__) . '/vendor/autoload.php', $this->dir];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        usleep(1_000_000);
        self::assertTrue(proc_get_status($proc)['running'], 'the settings write must wait while a save holds the lock');
        self::assertFalse(is_file($this->dir . '/settings.json'));
        flock($lock, LOCK_UN);
        fclose($lock);
        self::assertSame('done', stream_get_contents($pipes[1]));
        proc_close($proc);
        self::assertSame('From worker', (new Settings($this->dir))->name());
    }

    public function testInterleavedUpdatesDoNotLoseEachOther(): void
    {
        $s = new Settings($this->dir);
        $s->write(['name' => 'Base']);
        $cmd = [PHP_BINARY, __DIR__ . '/fixtures/settings_update_worker.php', dirname(__DIR__) . '/vendor/autoload.php', $this->dir, 'from_worker'];
        $proc = null;
        $pipes = [];
        // The first update has read the file and is still working when the second one starts.
        $s->update(function (array $all) use (&$proc, &$pipes, $cmd): array {
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            usleep(800_000);
            self::assertTrue(proc_get_status($proc)['running'], 'the second update must wait for the first');
            $all['from_main'] = 'main';
            return $all;
        });
        self::assertSame('done', stream_get_contents($pipes[1]));
        proc_close($proc);
        $all = $s->all();
        self::assertSame('main', $all['from_main'] ?? null);
        self::assertSame('worker', $all['from_worker'] ?? null);
        self::assertSame('Base', $all['name']);
    }

    public function testUpdateReturningNullWritesNothing(): void
    {
        $s = new Settings($this->dir);
        $s->write(['name' => 'Base']);
        $before = $s->hash();
        self::assertFalse($s->update(static fn(array $all): ?array => null));
        self::assertSame($before, $s->hash());
    }
}
