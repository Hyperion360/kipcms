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
        $lock = fopen($this->dir . '/.kip-save.lock', 'c');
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
}
