<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Admin\Saver;
use Kip\Cms\CachePurger;
use Kip\Cms\Document;
use Kip\Cms\Locks;
use Kip\Cms\Revisions;
use Kip\Cms\Settings;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Cms\Tick;
use PHPUnit\Framework\TestCase;

/** Lock files are runtime state: they live in the runtime directory, never in the content tree a repo tracks. */
final class RuntimeLocksTest extends TestCase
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

    /** @return list<string> */
    private function contentLocks(): array
    {
        $found = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->fx->content, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (str_ends_with($f->getFilename(), '.lock')) {
                $found[] = substr($f->getPathname(), strlen($this->fx->content) + 1);
            }
        }
        return $found;
    }

    public function testTheTickKeepsItsLockInTheConfiguredRuntimeDirectory(): void
    {
        $run = $this->fx->root . '/run';
        $config = $this->fx->config(false, ['runtime_dir' => $run]);
        Tick::fromConfig($config)->run();
        self::assertFileExists($run . '/kip-tick.lock');
        self::assertSame([], $this->contentLocks());
    }

    public function testTheRuntimeDirectoryDefaultsToTheDataDirectory(): void
    {
        Tick::fromConfig($this->fx->config(false))->run();
        self::assertFileExists($this->fx->data . '/kip-tick.lock');
        self::assertSame([], $this->contentLocks());
        self::assertSame($this->fx->data, Locks::runtimeDir($this->fx->config(false)));
        self::assertSame('/x/run', Locks::runtimeDir(['data_dir' => '/x/data', 'runtime_dir' => '/x/run/']));
    }

    public function testSavesAndSettingsWritesLeaveNoLockInContent(): void
    {
        $run = $this->fx->root . '/run';
        $config = $this->fx->config(false, ['runtime_dir' => $run]);
        $settings = Settings::fromConfig($config);
        $settings->update(static fn(array $d): array => $d + ['name' => 'Changed']);
        $saver = new Saver($this->fx->pdo(), $this->fx->indexer(), CachePurger::none(), new Revisions($this->fx->pdo()), $settings, $this->fx->content, null, null, $run);
        $saver->write('posts/2026-10-27-alpha.md', Document::load($this->fx->content . '/posts/2026-10-27-alpha.md')->withBody("Edited.\n"), 'boss@example.test', 'save');
        self::assertSame([], $this->contentLocks());
        self::assertFileExists($run . '/kip-save.lock');
    }

    public function testBareConstructorsStillAvoidTheContentDirectory(): void
    {
        $doc = new Document(['title' => 'x'], 'b');
        $doc->save($this->fx->content . '/posts/bare.md');
        self::assertSame([], $this->contentLocks());
        self::assertStringStartsNotWith($this->fx->content, Locks::file('x', $this->fx->content));
    }
}
