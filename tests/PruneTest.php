<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Export\LocalDestination;
use Kip\Cms\Export\S3Destination;
use Kip\Cms\Exporter;
use Kip\Cms\Redirects;
use Kip\Cms\S3;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Cms\Tests\Support\RecordingTransport;
use PHPUnit\Framework\TestCase;

/** Stale-file pruning for the static export: opt-in, bounded to the destination root. */
final class PruneTest extends TestCase
{
    private Fixture $fx;
    private string $out;
    private string $outside;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
        $this->out = $this->fx->root . '/dist';
        $this->outside = $this->fx->root . '/outside';
        mkdir($this->outside, 0775, true);
        file_put_contents($this->outside . '/precious.txt', 'keep me');
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function exporter(): Exporter
    {
        return new Exporter($this->fx->pdo(), new Redirects($this->fx->pdo()), Exporter::kernelRenderer($this->fx->app(false)));
    }

    public function testWithoutPruneNothingIsEverDeleted(): void
    {
        mkdir($this->out . '/old', 0775, true);
        file_put_contents($this->out . '/old/index.html', 'stale');
        file_put_contents($this->out . '/notes.txt', 'mine');
        $report = $this->exporter()->build(new LocalDestination($this->out));
        self::assertSame([], $report->pruned);
        self::assertFileExists($this->out . '/old/index.html');
        self::assertFileExists($this->out . '/notes.txt');
    }

    public function testPruneRemovesEverythingTheBuildNoLongerProducesAndEmptyDirectories(): void
    {
        $this->exporter()->build(new LocalDestination($this->out));
        mkdir($this->out . '/blog/gone', 0775, true);
        file_put_contents($this->out . '/blog/gone/index.html', 'stale');
        file_put_contents($this->out . '/notes.txt', 'unmanaged');
        $report = $this->exporter()->build(new LocalDestination($this->out), true);
        self::assertSame(['blog/gone/index.html', 'notes.txt'], $report->pruned);
        self::assertFileDoesNotExist($this->out . '/blog/gone/index.html');
        self::assertDirectoryDoesNotExist($this->out . '/blog/gone');
        self::assertFileDoesNotExist($this->out . '/notes.txt');
        self::assertFileExists($this->out . '/blog/alpha/index.html');
        self::assertFileExists($this->out . '/index.html');
    }

    public function testDryRunListsWhatWouldGoAndChangesNothing(): void
    {
        $this->exporter()->build(new LocalDestination($this->out));
        file_put_contents($this->out . '/stale.html', 'stale');
        file_put_contents($this->out . '/blog/alpha/index.html', 'edited by hand');
        $report = $this->exporter()->build(new LocalDestination($this->out), true, true);
        self::assertSame(['stale.html'], $report->pruned);
        self::assertTrue($report->dryRun);
        self::assertSame([], $report->written);
        self::assertFileExists($this->out . '/stale.html');
        self::assertSame('edited by hand', file_get_contents($this->out . '/blog/alpha/index.html'), 'a dry run writes nothing either');
    }

    public function testASymlinkedDirectoryIsNeverFollowedOutOfTheRoot(): void
    {
        $this->exporter()->build(new LocalDestination($this->out));
        symlink($this->outside, $this->out . '/escape');
        symlink($this->outside . '/precious.txt', $this->out . '/link.txt');
        $dry = (new LocalDestination($this->out))->prune(['index.html'], true);
        self::assertContains('escape', $dry);
        self::assertNotContains('escape/precious.txt', $dry);
        $this->exporter()->build(new LocalDestination($this->out), true);
        self::assertFileExists($this->outside . '/precious.txt');
        self::assertSame('keep me', file_get_contents($this->outside . '/precious.txt'));
        self::assertFalse(is_link($this->out . '/escape'));
        self::assertFalse(is_link($this->out . '/link.txt'));
    }

    public function testPruneRefusesAnEmptyKeepListOrAMissingRoot(): void
    {
        mkdir($this->out, 0775, true);
        file_put_contents($this->out . '/a.html', 'a');
        try {
            (new LocalDestination($this->out))->prune([], false);
            self::fail('an empty manifest must not delete everything');
        } catch (\Kip\Cms\Export\BuildException $e) {
            self::assertStringContainsString('KIP_E_BUILD_PRUNE', $e->getMessage());
        }
        self::assertFileExists($this->out . '/a.html');
        self::assertSame([], (new LocalDestination($this->fx->root . '/nope'))->prune(['x'], false));
        foreach (['', '/'] as $root) {
            try {
                (new LocalDestination($root))->prune(['x'], false);
                self::fail("root '$root' accepted");
            } catch (\Kip\Cms\Export\BuildException $e) {
                self::assertStringContainsString('KIP_E_BUILD_PRUNE', $e->getMessage());
            }
        }
    }

    public function testS3PruneListsThenDeletesOnlyKeysOutsideTheManifest(): void
    {
        $xml = '<ListBucketResult><IsTruncated>false</IsTruncated>'
            . '<Contents><Key>index.html</Key></Contents><Contents><Key>old/index.html</Key></Contents><Contents><Key>notes.txt</Key></Contents></ListBucketResult>';
        $t = new RecordingTransport([['status' => 200, 'headers' => [], 'body' => $xml]]);
        $dest = new S3Destination(new S3('https://acct.r2.cloudflarestorage.com', 'site', 'auto', 'k', 's', $t));
        self::assertSame(['notes.txt', 'old/index.html'], $dest->prune(['index.html'], false));
        self::assertSame(['GET', 'POST'], array_column($t->calls, 'method'));
        self::assertStringContainsString('<Key>old/index.html</Key>', $t->calls[1]['body']);
        self::assertStringNotContainsString('<Key>index.html</Key>', $t->calls[1]['body']);
    }

    public function testS3DryRunListsButNeverDeletes(): void
    {
        $xml = '<ListBucketResult><IsTruncated>false</IsTruncated><Contents><Key>old.html</Key></Contents></ListBucketResult>';
        $t = new RecordingTransport([['status' => 200, 'headers' => [], 'body' => $xml]]);
        $dest = new S3Destination(new S3('https://acct.r2.cloudflarestorage.com', 'site', 'auto', 'k', 's', $t));
        self::assertSame(['old.html'], $dest->prune(['index.html'], true));
        self::assertSame(['GET'], array_column($t->calls, 'method'));
    }

    public function testS3PruneWithAnEmptyManifestRefuses(): void
    {
        $t = new RecordingTransport([]);
        $dest = new S3Destination(new S3('https://acct.r2.cloudflarestorage.com', 'site', 'auto', 'k', 's', $t));
        $this->expectException(\Kip\Cms\Export\BuildException::class);
        $dest->prune([], false);
    }

    public function testTheCliPruneAndDryRunFlags(): void
    {
        $env = 'KIP_DATA_DIR=' . escapeshellarg($this->fx->data) . ' KIP_CONTENT_DIR=' . escapeshellarg($this->fx->content) . ' KIP_ORIGIN=';
        $run = function (string $args) use ($env): array {
            exec($env . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/demo/bin/kip') . ' cms:build ' . $args . ' 2>&1', $o, $code);
            return [$code, implode("\n", $o)];
        };
        [$code, $out] = $run('--out=' . escapeshellarg($this->out));
        self::assertSame(0, $code, $out);
        file_put_contents($this->out . '/stale.html', 'x');
        [$code, $out] = $run('--out=' . escapeshellarg($this->out));
        self::assertFileExists($this->out . '/stale.html');
        [$code, $out] = $run('--out=' . escapeshellarg($this->out) . ' --dry-run');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Would delete 1 file', $out);
        self::assertStringContainsString('stale.html', $out);
        self::assertFileExists($this->out . '/stale.html');
        [$code, $out] = $run('--out=' . escapeshellarg($this->out) . ' --prune');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Deleted 1 stale file', $out);
        self::assertFileDoesNotExist($this->out . '/stale.html');
        [$code] = $run('--out=' . escapeshellarg($this->out) . ' --prune=yes');
        self::assertSame(2, $code, 'flags take no value');
    }
}
