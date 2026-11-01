<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

final class BackupTest extends TestCase
{
    private Fixture $fx;
    private string $dir;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
        $this->dir = $this->fx->data . '/out';
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return array{0: int, 1: string} */
    private function kip(string $cmd): array
    {
        $env = 'KIP_DATA_DIR=' . escapeshellarg($this->fx->data) . ' KIP_CONTENT_DIR=' . escapeshellarg($this->fx->content);
        exec($env . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/demo/bin/kip') . ' ' . $cmd . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testTheCommandWritesAZipWithAConsistentCopyOfTheDatabase(): void
    {
        $this->fx->user('boss@example.test', true);
        [$code, $out] = $this->kip('cms:backup --dir=' . escapeshellarg($this->dir));
        self::assertSame(0, $code, $out);
        $zips = glob($this->dir . '/kip-backup-*.zip') ?: [];
        self::assertCount(1, $zips, $out);
        self::assertStringContainsString($zips[0], $out);
        self::assertSame('0600', substr(sprintf('%o', fileperms($zips[0])), -4));
        self::assertSame('0700', substr(sprintf('%o', fileperms($this->dir)), -4));

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zips[0]));
        self::assertNotFalse($zip->locateName('cms.sqlite'));
        self::assertFalse($zip->locateName('cache.sqlite'), 'the page cache is disposable and stays out');
        $copy = $this->fx->data . '/restored.sqlite';
        file_put_contents($copy, $zip->getFromName('cms.sqlite'));
        $zip->close();
        $pdo = new \PDO('sqlite:' . $copy);
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email = 'boss@example.test'")->fetchColumn());
        self::assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
    }

    public function testOldArchivesAreRemovedAndRecentOnesKept(): void
    {
        mkdir($this->dir, 0700, true);
        touch($this->dir . '/kip-backup-old.zip', time() - 40 * 86400);
        touch($this->dir . '/kip-backup-new.zip', time() - 2 * 86400);
        [$code, $out] = $this->kip('cms:backup --keep-days=14 --dir=' . escapeshellarg($this->dir));
        self::assertSame(0, $code, $out);
        self::assertFileDoesNotExist($this->dir . '/kip-backup-old.zip');
        self::assertFileExists($this->dir . '/kip-backup-new.zip');
    }

    public function testTheDefaultFolderIsBackupsInsideTheDataDirectory(): void
    {
        [$code, $out] = $this->kip('cms:backup');
        self::assertSame(0, $code, $out);
        self::assertCount(1, glob($this->fx->data . '/backups/kip-backup-*.zip') ?: []);
    }

    public function testBadFlagsArePrintedWithUsageAndExitTwo(): void
    {
        [$code, $out] = $this->kip('cms:backup --keep-days=zero');
        self::assertSame(2, $code);
        self::assertStringContainsString('Usage: php bin/kip cms:backup', $out);
        [$code] = $this->kip('cms:backup --nope=1');
        self::assertSame(2, $code);
    }
}
