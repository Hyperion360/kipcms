<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Document;
use Kip\Cms\Iso8601;
use Kip\Cms\ValidationReport;
use Kip\Cms\Validator;
use Kip\Cms\Violation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    private \PDO $db;
    private Validator $v;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-11-01T12:00:00Z');
        $this->db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        // Minimal slice of the section 3.3 schema; IndexerTest runs the gate against the real one.
        $this->db->exec('CREATE TABLE authors (id TEXT PRIMARY KEY, name TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE media_index (path TEXT PRIMARY KEY)');
        $this->db->exec('CREATE TABLE content_index (path TEXT PRIMARY KEY, type TEXT NOT NULL, status TEXT NOT NULL, slug TEXT NOT NULL)');
        $this->db->exec("INSERT INTO authors VALUES ('danilo', 'Danilo'), ('ghost', '')");
        $this->db->exec("INSERT INTO media_index VALUES ('media/2026/10/banner.jpg')");
        $this->db->exec("INSERT INTO content_index VALUES ('posts/taken.md', 'post', 'published', 'taken'), ('posts/draft.md', 'post', 'draft', 'draftslug'), ('pages/page-taken.md', 'page', 'published', 'taken')");
        $this->v = new Validator($this->db);
    }

    /** @return array<string, mixed> */
    private static function valid(): array
    {
        return [
            'title' => 'Announcing KipCMS',
            'slug' => 'announcing-kipcms',
            'type' => 'post',
            'status' => 'published',
            'published_at' => '2026-10-27T09:00:00-05:00',
            'author' => 'danilo',
            'summary' => 'KipCMS keeps markdown files canonical and SQLite disposable.',
            'tags' => ['cms', 'seo'],
        ];
    }

    /**
     * @param array<string, mixed> $meta
     * @return list<string>
     */
    private function codes(array $meta, bool $publish = true, string $path = 'posts/new.md'): array
    {
        $d = new Document($meta, 'body', $path);
        $viol = $publish ? $this->v->forPublish($d, $this->now) : $this->v->validate($d, $this->now);
        return array_map(static fn(Violation $x) => $x->code, $viol);
    }

    public function testValidPublish(): void
    {
        $this->assertSame([], $this->codes(self::valid()));
        $this->assertSame([], $this->codes(self::valid() + ['og_image' => 'media/2026/10/banner.jpg', 'canonical' => 'https://example.com/a', 'noindex' => false]));
    }

    public function testValidScheduledAndDocsAndPage(): void
    {
        $this->assertSame([], $this->codes(['status' => 'scheduled', 'published_at' => '2026-12-01T09:00:00Z'] + self::valid()));
        $this->assertSame([], $this->codes(['type' => 'docs', 'docs' => ['section' => 'guide', 'order' => 1]] + self::valid()));
        $this->assertSame([], $this->codes(['type' => 'page', 'slug' => 'about'] + self::valid()));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function validDrafts(): array
    {
        return [
            'empty frontmatter' => [[]],
            'title only' => [['title' => 'Just a title']],
            'status draft only' => [['status' => 'draft']],
            'long title is fine in a draft' => [['status' => 'draft', 'title' => str_repeat('x', 300)]],
            'bad author is fine in a draft' => [['status' => 'draft', 'author' => 'nobody']],
            'missing og image fine in a draft' => [['status' => 'draft', 'og_image' => 'media/none.jpg']],
            'taken slug fine in a draft' => [['status' => 'draft', 'slug' => 'taken']],
            'reserved page slug fine in a draft' => [['status' => 'draft', 'type' => 'page', 'slug' => 'blog']],
            'oversize summary fine in a draft' => [['status' => 'draft', 'summary' => str_repeat('x', 400)]],
        ];
    }

    /** @param array<string, mixed> $meta */
    #[DataProvider('validDrafts')]
    public function testValidDraft(array $meta): void
    {
        $this->assertSame([], $this->codes($meta, false));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function oneErrorPerRule(): array
    {
        $v = self::valid();
        return [
            'rule 1 title missing' => [array_diff_key($v, ['title' => 1]), 'KIP_E_TITLE_REQUIRED'],
            'rule 1 title blank' => [['title' => '   '] + $v, 'KIP_E_TITLE_REQUIRED'],
            'rule 1 title too long' => [['title' => str_repeat('x', 161)] + $v, 'KIP_E_TITLE_LENGTH'],
            'rule 2 slug uppercase' => [['slug' => 'Bad Slug'] + $v, 'KIP_E_SLUG_FORMAT'],
            'rule 2 slug underscore' => [['slug' => 'a_b'] + $v, 'KIP_E_SLUG_FORMAT'],
            'rule 2 slug not derivable' => [['title' => '!!!', 'slug' => ''] + $v, 'KIP_E_SLUG_REQUIRED'],
            'rule 3 type' => [['type' => 'video'] + $v, 'KIP_E_TYPE_INVALID'],
            'rule 3 status' => [['status' => 'live'] + $v, 'KIP_E_STATUS_INVALID'],
            'rule 4 published_at missing' => [array_diff_key($v, ['published_at' => 1]), 'KIP_E_PUBLISHED_AT_REQUIRED'],
            'rule 4 published_at garbage' => [['published_at' => 'next tuesday'] + $v, 'KIP_E_PUBLISHED_AT_FORMAT'],
            'rule 4 published_at impossible date' => [['published_at' => '2026-02-30'] + $v, 'KIP_E_PUBLISHED_AT_FORMAT'],
            'rule 4 published_at not a string' => [['published_at' => 20261027] + $v, 'KIP_E_PUBLISHED_AT_FORMAT'],
            'rule 4 scheduled in the past' => [['status' => 'scheduled', 'published_at' => '2026-10-01T00:00:00Z'] + $v, 'KIP_E_PUBLISHED_AT_PAST'],
            'rule 4 scheduled without date' => [['status' => 'scheduled'] + array_diff_key($v, ['published_at' => 1]), 'KIP_E_PUBLISHED_AT_REQUIRED'],
            'rule 5 summary missing' => [array_diff_key($v, ['summary' => 1]), 'KIP_E_SUMMARY_REQUIRED'],
            'rule 5 summary empty' => [['summary' => ''] + $v, 'KIP_E_SUMMARY_REQUIRED'],
            'rule 5 summary too long' => [['summary' => str_repeat('x', 161)] + $v, 'KIP_E_SUMMARY_LENGTH'],
            'rule 6 author missing' => [array_diff_key($v, ['author' => 1]), 'KIP_E_AUTHOR_REQUIRED'],
            'rule 6 author unknown' => [['author' => 'nobody'] + $v, 'KIP_E_AUTHOR_UNKNOWN'],
            'rule 6 author empty name' => [['author' => 'ghost'] + $v, 'KIP_E_AUTHOR_UNKNOWN'],
            'rule 7 tag format' => [['tags' => ['Good', 'ok']] + $v, 'KIP_E_TAG_FORMAT'],
            'rule 7 too many tags' => [['tags' => ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i']] + $v, 'KIP_E_TAGS_MAX'],
            'rule 7 duplicate tags' => [['tags' => ['a', 'a']] + $v, 'KIP_E_TAG_DUPLICATE'],
            'rule 7 tags not a list' => [['tags' => 'cms'] + $v, 'KIP_E_FIELD_TYPE'],
            'rule 8 og_image missing' => [['og_image' => 'media/nope.jpg'] + $v, 'KIP_E_OG_IMAGE_MISSING'],
            'rule 9 docs section missing' => [['type' => 'docs', 'docs' => ['order' => 1]] + $v, 'KIP_E_DOCS_SECTION_REQUIRED'],
            'rule 9 docs order missing' => [['type' => 'docs', 'docs' => ['section' => 'guide']] + $v, 'KIP_E_DOCS_ORDER_REQUIRED'],
                        'rule 10 slug collision same type' => [['slug' => 'taken'] + $v, 'KIP_E_SLUG_COLLISION'],
            'rule 10 reserved page slug blog' => [['type' => 'page', 'slug' => 'blog'] + $v, 'KIP_E_SLUG_RESERVED'],
            'rule 10 reserved page slug admin' => [['type' => 'page', 'slug' => 'admin'] + $v, 'KIP_E_SLUG_RESERVED'],
            'rule 10 reserved page slug search' => [['type' => 'page', 'slug' => 'search'] + $v, 'KIP_E_SLUG_RESERVED'],
            'rule 11 canonical relative' => [['canonical' => '/a/b'] + $v, 'KIP_E_CANONICAL_URL'],
            'rule 11 canonical ftp' => [['canonical' => 'ftp://example.com/a'] + $v, 'KIP_E_CANONICAL_URL'],
            'rule 11 canonical javascript' => [['canonical' => 'javascript:alert(1)'] + $v, 'KIP_E_CANONICAL_URL'],
            'rule 11 noindex string' => [['noindex' => 'yes'] + $v, 'KIP_E_NOINDEX_TYPE'],
        ];
    }

    /** @param array<string, mixed> $meta */
    #[DataProvider('oneErrorPerRule')]
    public function testEachRuleProducesItsStableCode(array $meta, string $code): void
    {
        $this->assertSame([$code], $this->codes($meta));
    }

    public function testDocsBlockMissingReportsBothFields(): void
    {
        $this->assertSame(['KIP_E_DOCS_SECTION_REQUIRED', 'KIP_E_DOCS_ORDER_REQUIRED'], $this->codes(['type' => 'docs'] + self::valid()));
    }

    public function testRulesWithoutDraftExemptionStillApplyToDrafts(): void
    {
        $this->assertSame(['KIP_E_SLUG_FORMAT'], $this->codes(['status' => 'draft', 'slug' => 'Bad Slug'], false));
        $this->assertSame(['KIP_E_TYPE_INVALID'], $this->codes(['status' => 'draft', 'type' => 'video'], false));
        $this->assertSame(['KIP_E_TAG_FORMAT'], $this->codes(['status' => 'draft', 'tags' => ['Bad Tag']], false));
        $this->assertSame(['KIP_E_PUBLISHED_AT_FORMAT'], $this->codes(['status' => 'draft', 'published_at' => 'soon'], false));
        $this->assertSame(['KIP_E_CANONICAL_URL'], $this->codes(['status' => 'draft', 'canonical' => 'nope'], false));
        $this->assertSame(['KIP_E_DOCS_SECTION_REQUIRED', 'KIP_E_DOCS_ORDER_REQUIRED'], $this->codes(['status' => 'draft', 'type' => 'docs'], false));
    }

    public function testValidateAppliesTheFullGateToPublishedAndScheduled(): void
    {
        $this->assertContains('KIP_E_SUMMARY_REQUIRED', $this->codes(['status' => 'published', 'title' => 'x'], false));
        $this->assertContains('KIP_E_SUMMARY_REQUIRED', $this->codes(['status' => 'scheduled', 'title' => 'x', 'published_at' => '2027-01-01'], false));
    }

    public function testForPublishOnADraftDocumentGatesItAsIfPublishing(): void
    {
        $codes = $this->codes(['status' => 'draft', 'title' => 'T'], true);
        $this->assertContains('KIP_E_SUMMARY_REQUIRED', $codes);
        $this->assertContains('KIP_E_AUTHOR_REQUIRED', $codes);
        $this->assertContains('KIP_E_PUBLISHED_AT_REQUIRED', $codes);
    }

    public function testSlugCollisionIgnoresSelfOtherTypesAndDrafts(): void
    {
        $this->assertSame([], $this->codes(['slug' => 'taken'] + self::valid(), true, 'posts/taken.md'));
        $this->assertSame([], $this->codes(['slug' => 'draftslug'] + self::valid()));
        $this->assertSame([], $this->codes(['type' => 'docs', 'slug' => 'taken', 'docs' => ['section' => 's', 'order' => 1]] + self::valid()));
        $this->assertSame(['KIP_E_SLUG_COLLISION'], $this->codes(['type' => 'page', 'slug' => 'taken'] + self::valid()));
    }

    public function testReservedSlugsOnlyBindPages(): void
    {
        $this->assertSame([], $this->codes(['slug' => 'blog'] + self::valid()));
        foreach (['blog', 'tag', 'author', 'docs', 'search', 'admin'] as $slug) {
            $this->assertSame(['KIP_E_SLUG_RESERVED'], $this->codes(['type' => 'page', 'slug' => $slug] + self::valid()), $slug);
        }
        // dotted reserved routes can never be slugs: the format rule catches them first
        $this->assertSame(['KIP_E_SLUG_FORMAT'], $this->codes(['type' => 'page', 'slug' => 'sitemap.xml'] + self::valid()));
    }

    public function testSlugIsDerivedFromTitleWhenAbsent(): void
    {
        $meta = array_diff_key(self::valid(), ['slug' => 1]);
        $this->assertSame([], $this->codes($meta));
        $this->assertSame(['KIP_E_SLUG_COLLISION'], $this->codes(['title' => 'Taken'] + $meta));
    }

    public function testCollectsEveryViolationInOnePass(): void
    {
        $codes = $this->codes(['status' => 'published', 'type' => 'video', 'slug' => 'Bad', 'tags' => ['A', 'A'], 'canonical' => 'x', 'noindex' => 'no', 'og_image' => 'media/zzz.jpg']);
        foreach (['KIP_E_TYPE_INVALID', 'KIP_E_SLUG_FORMAT', 'KIP_E_TITLE_REQUIRED', 'KIP_E_PUBLISHED_AT_REQUIRED', 'KIP_E_SUMMARY_REQUIRED', 'KIP_E_AUTHOR_REQUIRED', 'KIP_E_TAG_FORMAT', 'KIP_E_TAG_DUPLICATE', 'KIP_E_OG_IMAGE_MISSING', 'KIP_E_CANONICAL_URL', 'KIP_E_NOINDEX_TYPE'] as $c) {
            $this->assertContains($c, $codes);
        }
    }

    public function testViolationsCarryFileLineAndHint(): void
    {
        $raw = "---\ntitle: Hello\nslug: Bad Slug\nsummary: \"\"\ntags: [A]\ndocs:\n  section: x\n---\nbody";
        $d = Document::fromString($raw, 'posts/hello.md');
        $by = [];
        foreach ($this->v->forPublish($d, $this->now) as $x) {
            $by[$x->code] = $x;
        }
        $this->assertSame('posts/hello.md', $by['KIP_E_SLUG_FORMAT']->file);
        $this->assertSame(3, $by['KIP_E_SLUG_FORMAT']->line);
        $this->assertSame('slug', $by['KIP_E_SLUG_FORMAT']->field);
        $this->assertSame('slug: bad-slug', $by['KIP_E_SLUG_FORMAT']->hint);
        $this->assertSame(4, $by['KIP_E_SUMMARY_REQUIRED']->line);
        $this->assertSame(5, $by['KIP_E_TAG_FORMAT']->line);
        $this->assertSame("use 'a'", $by['KIP_E_TAG_FORMAT']->hint);
        $this->assertNull($by['KIP_E_AUTHOR_REQUIRED']->line);
        $this->assertStringContainsString('available authors: danilo, ghost', (string) $by['KIP_E_AUTHOR_REQUIRED']->hint);
        $this->assertStringContainsString('posts/hello.md:3 KIP_E_SLUG_FORMAT slug:', (string) $by['KIP_E_SLUG_FORMAT']);
        $this->assertSame('KIP_E_SLUG_FORMAT', $by['KIP_E_SLUG_FORMAT']->toArray()['code']);
    }

    public function testNestedDocsLineRecovery(): void
    {
        $raw = "---\ntype: docs\ndocs:\n  section: guide\n---\n";
        $viol = $this->v->validate(Document::fromString($raw, 'docs/a.md'), $this->now);
        $this->assertSame('KIP_E_DOCS_ORDER_REQUIRED', $viol[0]->code);
        $this->assertSame('docs.order', $viol[0]->field);
        $this->assertSame(3, $viol[0]->line);
    }

    public function testNoAuthorsYetHintTeachesTheFirstPublishPath(): void
    {
        $this->db->exec('DELETE FROM authors');
        $viol = $this->v->forPublish(new Document(array_diff_key(self::valid(), ['author' => 1]), '', 'p.md'), $this->now);
        $hint = '';
        foreach ($viol as $x) {
            if ($x->code === 'KIP_E_AUTHOR_REQUIRED') {
                $hint = (string) $x->hint;
            }
        }
        $this->assertStringContainsString('content/authors/<id>.md', $hint);
    }

    public function testUnknownKeysPassThroughValidationAndRoundTrip(): void
    {
        $meta = self::valid() + [
            'sources' => [['url' => 'https://example.com/a', 'title' => 'A: B']],
            'fact_check' => ['status' => 'verified', 'claims' => ['a', 'b']],
            'citations' => [['key' => 'smith2024', 'page' => 12]],
            'x_custom' => 'kept',
        ];
        $this->assertSame([], $this->codes($meta));
        $doc = new Document($meta, "body\n");
        $reloaded = Document::fromString($doc->render());
        $this->assertSame($meta, $reloaded->meta);
        $this->assertSame([], $this->v->forPublish($reloaded, $this->now));
    }

    public function testReportDedupesCapsAndCountsHidden(): void
    {
        $report = new ValidationReport(50, 10);
        $dup = new Violation('KIP_E_X', 'f', 'm', 'a.md');
        $report->add([$dup, $dup, new Violation('KIP_E_X', 'f', 'm', 'b.md')]);
        $this->assertSame(2, $report->total());
        $many = [];
        for ($i = 0; $i < 70; $i++) {
            $many[] = new Violation('KIP_E_Y', 'f', 'm', "p$i.md");
        }
        $report->add($many);
        $this->assertSame(72, $report->total());
        $this->assertCount(50, $report->collected());
        $this->assertCount(10, $report->shown());
        $this->assertSame(62, $report->hidden());
        $this->assertFalse($report->isEmpty());
        $this->assertTrue((new ValidationReport())->isEmpty());
    }

    public function testValidateAllCollectsAcrossFilesWithoutFailingFast(): void
    {
        $docs = [];
        for ($i = 0; $i < 60; $i++) {
            $docs[] = new Document(['status' => 'published'], '', "posts/p$i.md");
        }
        $report = $this->v->validateAll($docs, $this->now);
        $this->assertCount(50, $report->collected());
        $this->assertGreaterThan(60, $report->total());
        $this->assertCount(10, $report->shown());
    }

    public function testIso8601Normalization(): void
    {
        $this->assertSame('2026-10-27T14:00:00Z', Iso8601::toUtc('2026-10-27T09:00:00-05:00'));
        $this->assertSame('2026-10-27T09:00:00Z', Iso8601::toUtc('2026-10-27T09:00:00Z'));
        $this->assertSame('2026-10-27T09:00:00Z', Iso8601::toUtc('2026-10-27T09:00'));
        $this->assertSame('2026-10-27T00:00:00Z', Iso8601::toUtc('2026-10-27'));
        $this->assertSame('2026-10-27T04:00:00Z', Iso8601::toUtc('2026-10-27T09:00:00+0500'));
        $this->assertSame('2026-10-27T09:00:00Z', Iso8601::toUtc('2026-10-27T09:00:00.123Z'));
        $this->assertNull(Iso8601::toUtc('2026-13-01'));
        $this->assertNull(Iso8601::toUtc('2026-10-27T25:00:00Z'));
        $this->assertNull(Iso8601::toUtc('yesterday'));
        // mixed offsets order correctly once normalized, unlike the raw strings
        $a = '2026-10-27T09:00:00-05:00';
        $b = '2026-10-27T11:00:00+02:00';
        $this->assertTrue($a < $b);
        $this->assertTrue(Iso8601::toUtc($a) > Iso8601::toUtc($b));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function sections(): array
    {
        return [
            'plain' => ['guide', true],
            'hyphen and underscore' => ['getting-started_2', true],
            'spaces and capitals' => ['Getting Started', false],
            'trailing newline' => ["guide\n", false],
            'nested' => ['a/b', false],
            'leading hyphen' => ['-guide', false],
            'double hyphen' => ['a--b', false],
        ];
    }

    #[DataProvider('sections')]
    public function testDocsSectionMustBeSomethingTheRouterCanServe(string $section, bool $ok): void
    {
        $codes = $this->codes(['type' => 'docs', 'docs' => ['section' => $section, 'order' => 1]] + self::valid());
        $this->assertSame($ok ? [] : ['KIP_E_DOCS_SECTION_FORMAT'], $codes);
        $this->assertSame($ok, preg_match(Validator::SEGMENT_RE, $section) === 1);
    }

    public function testSlugAndTagPatternsRejectATrailingNewline(): void
    {
        $this->assertContains('KIP_E_SLUG_FORMAT', $this->codes(['slug' => "good-slug\n"] + self::valid()));
        $this->assertContains('KIP_E_TAG_FORMAT', $this->codes(['tags' => ["cms\n"]] + self::valid()));
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function publishedAtForms(): array
    {
        return [
            'date only is UTC midnight' => ['2026-10-27', []],
            'with Z' => ['2026-10-27T09:00:00Z', []],
            'with offset' => ['2026-10-27T09:00:00-05:00', []],
            'time without offset' => ['2026-10-27T09:00:00', ['KIP_E_PUBLISHED_AT_TIMEZONE']],
            'short time without offset' => ['2026-10-27 09:00', ['KIP_E_PUBLISHED_AT_TIMEZONE']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('publishedAtForms')]
    public function testATimeWithoutAnOffsetIsRefusedWithATeachingHint(string $value, array $expected): void
    {
        $this->assertSame($expected, $this->codes(['published_at' => $value] + self::valid()));
        if ($expected !== []) {
            $viol = $this->v->validate(new Document(['published_at' => $value] + self::valid(), ''), $this->now);
            $this->assertStringContainsString('Z', (string) $viol[0]->hint);
            $this->assertStringContainsString('-05:00', (string) $viol[0]->hint);
        }
    }
}
