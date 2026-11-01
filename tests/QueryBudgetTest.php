<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\DocsNav;
use Kip\Cms\Query;
use Kip\Cms\Search;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Database;
use PHPUnit\Framework\TestCase;

final class QueryBudgetTest extends TestCase
{
    private Fixture $fx;
    private Database $db;
    /** @var list<string> */
    private array $seen = [];

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
        $this->db = new Database('sqlite:' . $this->fx->data . '/cms.sqlite');
        $this->db->onQuery(function (string $sql): void {
            $this->seen[] = $sql;
        });
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return array<string, array{0: string, 1: array{0: string, 1: list<mixed>}}> */
    public static function statements(): array
    {
        return [
            'post' => ['post', Query::postSql('alpha')],
            'page' => ['page', Query::pageSql('about')],
            'feed' => ['feed', Query::feedSql(1)],
            'feed page 2' => ['feed2', Query::feedSql(2)],
            'tag' => ['tag', Query::tagSql('cms', 1)],
            'author' => ['author', Query::authorSql('danilo', 1)],
            'docs page' => ['docs', Query::docsPageSql('guide', 'install')],
            'docs sidebar' => ['sidebar', Query::docsSidebarSql()],
            'rss' => ['rss', Query::rssSql()],
        ];
    }

    /** @param array{0: string, 1: list<mixed>} $q */
    #[\PHPUnit\Framework\Attributes\DataProvider('statements')]
    public function testEveryStatementUsesAnIndexNotATableScan(string $name, array $q): void
    {
        $this->assertNoTableScan($q);
    }

    public function testSearchUsesTheFullTextIndex(): void
    {
        $q = Query::searchSql('zebra', null);
        self::assertNotNull($q);
        $this->assertNoTableScan($q);
        $plan = implode("\n", $this->plan($q));
        self::assertStringContainsString('content_search', $plan);
    }

    public function testPostLookupPicksThePartialSlugIndex(): void
    {
        $plan = implode("\n", $this->plan(Query::postSql('alpha')));
        self::assertStringContainsString('idx_content_slug', $plan);
    }

    public function testEachPublicPageCostsOneStatement(): void
    {
        $query = new Query($this->db);
        $calls = [
            'post' => fn() => $query->post('alpha'),
            'missing post' => fn() => $query->post('nope'),
            'page' => fn() => $query->page('about'),
            'feed' => fn() => $query->feed(),
            'tag' => fn() => $query->tag('cms'),
            'author' => fn() => $query->author('danilo'),
            'docs page' => fn() => $query->docsPage('guide', 'install'),
            'docs sidebar' => fn() => $query->docsSidebar(),
            'search' => fn() => $query->search('zebra'),
            'sitemap' => fn() => $query->sitemapRows(),
            'rss' => fn() => $query->rssPosts(),
        ];
        foreach ($calls as $label => $call) {
            $this->seen = [];
            $call();
            self::assertLessThanOrEqual(1, count($this->seen), "$label ran " . count($this->seen) . ' statements');
        }
    }

    public function testPostCarriesRelatedAndTagsInTheSameRow(): void
    {
        $post = (new Query($this->db))->post('alpha');
        self::assertNotNull($post);
        self::assertSame(['cms', 'seo'], $post['tags']);
        $slugs = array_column($post['related'], 'slug');
        self::assertSame(['gamma', 'beta'], $slugs);
        self::assertStringContainsString('<strong>world</strong>', $post['html']);
        self::assertSame('Danilo', $post['author_name']);
    }

    public function testDraftsAndScheduledNeverSurface(): void
    {
        $q = new Query($this->db);
        self::assertNull($q->post('secret-draft'));
        self::assertNull($q->post('coming-later'));
        self::assertNull($q->page('hidden'));
        $slugs = array_column($q->feed()['posts'], 'slug');
        self::assertSame(['gamma', 'beta', 'alpha'], $slugs);
        self::assertSame(['gamma', 'beta', 'alpha'], array_column($q->tag('cms')['posts'], 'slug'));
        self::assertSame([], $q->tag('nothing')['posts']);
    }

    public function testFeedReportsNextPageWithoutAnExtraQuery(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $d = sprintf('2026-09-%02dT09:00:00Z', $i);
            $this->fx->write("posts/2026-09-$i-p$i.md", $this->fx->post("P$i", $d));
        }
        $this->fx->reindex();
        $q = new Query($this->db);
        $first = $q->feed(1);
        self::assertCount(Query::PER_PAGE, $first['posts']);
        self::assertTrue($first['hasNext']);
        $second = $q->feed(2);
        self::assertCount(5, $second['posts']);
        self::assertFalse($second['hasNext']);
    }

    public function testAuthorPageAndMissingAuthor(): void
    {
        $q = new Query($this->db);
        $a = $q->author('danilo');
        self::assertNotNull($a);
        self::assertSame('Danilo', $a['name']);
        self::assertSame(['gamma', 'beta', 'alpha'], array_column($a['posts'], 'slug'));
        $quiet = $q->author('quiet');
        self::assertNotNull($quiet);
        self::assertSame([], $quiet['posts']);
        self::assertNull($q->author('ghost'));
    }

    public function testDocsPageSidebarKeepsMissingOrderDistinctFromZero(): void
    {
        $row = (new Query($this->db))->docsPage('reference', 'api');
        self::assertNotNull($row);
        $byslug = array_column($row['sidebar'], null, 'slug');
        self::assertNull($byslug['api']['order']);
        self::assertSame(1, $byslug['cli']['order']);
        $sections = DocsNav::sections($row['sidebar']);
        self::assertSame(['guide', 'reference'], array_column($sections, 'section'));
        self::assertSame(['cli', 'api'], array_column($sections[1]['pages'], 'slug'));
        self::assertNull((new Query($this->db))->docsPage('guide', 'cli'));
    }

    public function testDocsNeighborsCrossSections(): void
    {
        $row = (new Query($this->db))->docsPage('guide', 'config');
        self::assertNotNull($row);
        $n = DocsNav::neighbors($row['sidebar'], 'guide', 'config');
        self::assertSame('install', $n['prev']['slug'] ?? null);
        self::assertSame('cli', $n['next']['slug'] ?? null);
    }

    public function testSearchFindsAcrossTypesAndFilters(): void
    {
        $q = new Query($this->db);
        $all = $q->search('zebra');
        self::assertEqualsCanonicalizing(['alpha', 'about', 'config'], array_column($all, 'slug'));
        self::assertSame(['config'], array_column($q->search('zebra', 'docs'), 'slug'));
    }

    public function testHostileSearchInputNeverReachesTheFtsGrammar(): void
    {
        $q = new Query($this->db);
        foreach (['"', 'zebra OR', 'NEAR(', 'title:x*', '", "', '-', '', '   '] as $hostile) {
            self::assertIsArray($q->search($hostile), $hostile);
        }
        self::assertSame([], $q->search('"'));
    }

    public function testSnippetMarkupIsEscapedAndMarksSurvive(): void
    {
        $this->fx->write('posts/2026-10-31-xss.md', $this->fx->post('Xss', '2026-10-31T09:00:00Z', '', "Look <img src=x onerror=alert(1)> at the vortex here.\n"));
        $this->fx->reindex();
        $rows = (new Query($this->db))->search('vortex');
        self::assertCount(1, $rows);
        $html = Search::mark($rows[0]['snippet']);
        self::assertStringContainsString('<mark>vortex</mark>', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img', $html);
    }

    public function testMarkDropsUnpairedDelimitersAndEscapesEverything(): void
    {
        self::assertSame('a &lt;b&gt;', Search::mark('a <b>'));
        self::assertSame('x', Search::mark(Search::MARK_OPEN . 'x'));
        self::assertSame('<mark>x</mark>', Search::mark(Search::MARK_OPEN . 'x' . Search::MARK_CLOSE));
        self::assertNull(Search::matchExpression('" - ()'));
        self::assertSame('"a" "OR" "b"', Search::matchExpression('a" OR(b'));
    }

    /** @param array{0: string, 1: list<mixed>} $q */
    private function assertNoTableScan(array $q): void
    {
        foreach ($this->plan($q) as $line) {
            self::assertDoesNotMatchRegularExpression(
                '/^SCAN (ci|a|t|t1|t2|r|c|h|authors|content_index|content_html|content_tags)\b/',
                $line,
                "Table scan in plan: $line\nSQL: {$q[0]}"
            );
        }
    }

    /**
     * @param array{0: string, 1: list<mixed>} $q
     * @return list<string>
     */
    private function plan(array $q): array
    {
        $stmt = $this->fx->pdo()->prepare('EXPLAIN QUERY PLAN ' . $q[0]);
        $stmt->execute($q[1]);
        return array_map(static fn(array $r): string => (string) $r['detail'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }
}
