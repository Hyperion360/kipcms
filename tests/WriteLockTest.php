<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\ContentDb;
use Kip\Cms\Indexer;
use PHPUnit\Framework\TestCase;

/** The index transaction takes the write lock up front, so a second process cannot slip in mid-pass. */
final class WriteLockTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kip-lock-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/content/pages', 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testIndexPassHoldsTheWriteLockFromTheFirstRead(): void
    {
        $a = ContentDb::open($this->dir . '/i.db');
        ContentDb::migrate($a);
        $b = ContentDb::open($this->dir . '/i.db');
        $b->exec('PRAGMA busy_timeout = 0');
        file_put_contents($this->dir . '/content/pages/about.md', "---\ntitle: About\ntype: page\nstatus: published\n---\nAbout.\n");

        $blocked = null;
        // The clock is read after the indexer's first SELECT, inside its transaction.
        $clock = function () use ($b, &$blocked): int {
            try {
                $b->exec("INSERT INTO cms_meta (k, v) VALUES ('other', '1')");
                $blocked = false;
            } catch (\PDOException) {
                $blocked = true;
            }
            return 1_900_000_000;
        };
        $report = (new Indexer($a, $this->dir . '/content', $clock))->indexFile('pages/about.md');

        self::assertTrue($blocked, 'a second connection must not write while an index pass is open');
        self::assertSame(['pages/about.md'], $report->indexed);
    }

    public function testRedirectsOwnTransactionAlsoTakesTheWriteLockUpFront(): void
    {
        $a = ContentDb::open($this->dir . '/r.db');
        ContentDb::migrate($a);
        $b = ContentDb::open($this->dir . '/r.db');
        $b->exec('PRAGMA busy_timeout = 0');
        $blocked = null;
        $clock = function () use ($b, &$blocked): int {
            try {
                $b->exec("INSERT INTO cms_meta (k, v) VALUES ('other', '1')");
                $blocked = false;
            } catch (\PDOException) {
                $blocked = true;
            }
            return 1_900_000_000;
        };
        (new \Kip\Cms\Redirects($a, null, $clock))->put('/old', '/new');
        self::assertTrue($blocked);
    }
}
