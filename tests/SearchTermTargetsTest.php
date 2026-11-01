<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Performance;
use Kip\Cms\Tests\Support\AdminHelpers;
use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

/** search_term_targets joined to the stored Search Console query numbers. */
final class SearchTermTargetsTest extends TestCase
{
    use AdminHelpers;

    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->write('posts/2026-09-01-targeted.md', $this->fx->post('Targeted', '2026-09-01T09:00:00Z', "search_term_targets: [Kip CMS, never seen, 42]\n"));
        $this->fx->reindex();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function query(string $date, string $q, int $clicks, int $impressions, float $position): void
    {
        $this->fx->pdo()->prepare('INSERT INTO gsc_queries (snapshot_date, query, clicks, impressions, position) VALUES (?, ?, ?, ?, ?)')->execute([$date, $q, $clicks, $impressions, $position]);
        $this->fx->pdo()->prepare('INSERT OR IGNORE INTO gsc_pages (snapshot_date, path, clicks, impressions, ctr, position) VALUES (?, ?, 0, 0, 0, 0)')->execute([$date, '/blog/targeted']);
    }

    public function testTargetsJoinToQueryNumbersCaseInsensitively(): void
    {
        $this->query('2026-10-30', 'kip cms', 4, 100, 3.0);
        $this->query('2026-10-31', 'KIP CMS', 6, 300, 7.0);
        $rows = (new Performance($this->fx->pdo()))->targets();
        $by = [];
        foreach ($rows as $r) {
            $by[$r['term']] = $r;
        }
        self::assertSame('/blog/targeted', $by['kip cms']['url']);
        self::assertSame(10, $by['kip cms']['clicks']);
        self::assertSame(400, $by['kip cms']['impressions']);
        self::assertEqualsWithDelta(6.0, $by['kip cms']['position'], 0.001);
        self::assertTrue($by['kip cms']['seen']);
        self::assertFalse($by['never seen']['seen']);
        self::assertSame(0, $by['never seen']['impressions']);
        self::assertArrayNotHasKey('42', $by, 'non-string entries are ignored');
    }

    public function testNoSearchConsoleDataMeansNoRowsAndNoNotes(): void
    {
        $p = new Performance($this->fx->pdo());
        self::assertSame([], $p->targets());
        self::assertSame([], $p->unresolvedTargets());
    }

    public function testUnresolvedTargetsNameThePageAndTheTerm(): void
    {
        $this->query('2026-10-31', 'kip cms', 1, 10, 5.0);
        $notes = (new Performance($this->fx->pdo()))->unresolvedTargets();
        self::assertCount(1, $notes);
        self::assertStringContainsString("'never seen'", $notes[0]);
        self::assertStringContainsString('/blog/targeted', $notes[0]);
    }

    public function testTheAdminReportShowsTargetsEscaped(): void
    {
        $this->fx->write('posts/2026-09-02-hostile.md', $this->fx->post('Hostile', '2026-09-02T09:00:00Z', "search_term_targets: ['<b>x</b>']\n"));
        $this->fx->reindex();
        $this->query('2026-10-31', 'kip cms', 5, 50, 2.0);
        $body = $this->admin($this->fx)->get('/admin/cms/performance')->body;
        self::assertStringContainsString('Search term targets', $body);
        self::assertStringContainsString('kip cms', $body);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $body);
        self::assertStringNotContainsString('<b>x</b>', $body);
    }

    public function testTargetsUseAFixedNumberOfStatementsHoweverManyTermsThereAre(): void
    {
        $terms = [];
        for ($i = 1; $i <= 40; $i++) {
            $terms[] = "term $i";
            $this->query('2026-10-31', "term $i", $i, 10 * $i, 2.0);
        }
        $this->fx->write('posts/2026-09-02-many.md', $this->fx->post('Many', '2026-09-02T09:00:00Z', 'search_term_targets: [' . implode(', ', $terms) . "]\n"));
        $this->fx->reindex();
        $counting = new class ('sqlite:' . $this->fx->data . '/cms.sqlite') extends \PDO {
            public int $statements = 0;

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                $this->statements++;
                return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
            }

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->statements++;
                return parent::prepare($query, $options);
            }
        };
        $counting->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $counting->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $rows = (new Performance($counting))->targets();
        self::assertGreaterThanOrEqual(40, count($rows));
        self::assertLessThanOrEqual(3, $counting->statements, 'anchor, pages and one query for every term');
        $by = [];
        foreach ($rows as $r) {
            $by[$r['term']] = $r;
        }
        self::assertSame(7, $by['term 7']['clicks']);
        self::assertSame(280, $by['term 28']['impressions']);
    }
}
