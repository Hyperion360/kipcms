<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Admin\Csv;
use Kip\Cms\Admin\SettingsForm;
use Kip\Cms\ContentDb;
use Kip\Cms\Tests\Support\AdminHelpers;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class ContentAdminTest extends TestCase
{
    use AdminHelpers;

    private Fixture $fx;
    private TestClient $http;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
        $this->http = $this->admin($this->fx);
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @param array<string, string> $over */
    private function pform(array $over = []): array
    {
        return $this->form($over + ['author' => 'danilo']);
    }

    private function anon(): TestClient
    {
        return new TestClient($this->fx->app());
    }

    private function settingsForm(array $over = []): array
    {
        return $over + [
            'name' => 'Renamed Site', 'description' => 'New words.', 'base_url' => 'https://example.test/',
            'org_type' => 'Organization', 'org_name' => 'Acme', 'timezone' => 'UTC', 'logo' => '', 'same_as' => '',
        ];
    }

    // Settings

    public function testSettingsSaveWritesTheFileAndPurgesTheWholeCache(): void
    {
        $anon = $this->anon();
        self::assertStringContainsString('Demo Site', $anon->get('/about')->body);
        $anon->get('/robots.txt');
        self::assertSame('HIT', $this->cacheState($this->fx, '/about'));
        self::assertSame('HIT', $this->cacheState($this->fx, '/robots.txt'));

        $r = $this->http->postWithToken('/admin/cms/settings/save', $this->settingsForm());
        self::assertSame(302, $r->status);

        self::assertSame('MISS', $this->cacheState($this->fx, '/about'));
        self::assertSame('MISS', $this->cacheState($this->fx, '/robots.txt'));
        self::assertStringContainsString('Renamed Site', (new TestClient($this->fx->app()))->get('/about')->body);
        $saved = json_decode((string) file_get_contents($this->fx->content . '/settings.json'), true);
        self::assertSame('https://example.test', $saved['base_url'], 'trailing slash is stripped');
        self::assertSame('Acme', $saved['org_name']);
    }

    public function testSettingsKeepKeysTheFormDoesNotCarry(): void
    {
        $this->fx->write('settings.json', json_encode(['name' => 'X', 'base_url' => 'https://example.test', 'custom' => ['a' => 1]], JSON_THROW_ON_ERROR));
        $this->http->postWithToken('/admin/cms/settings/save', $this->settingsForm());
        $saved = json_decode((string) file_get_contents($this->fx->content . '/settings.json'), true);
        self::assertSame(['a' => 1], $saved['custom']);
    }

    /** @return iterable<string, array{0: array<string, string>}> */
    public static function badSettings(): iterable
    {
        yield 'relative base url' => [['base_url' => '/just/a/path']];
        yield 'ftp base url' => [['base_url' => 'ftp://example.test']];
        yield 'javascript base url' => [['base_url' => 'javascript:alert(1)']];
        yield 'empty base url' => [['base_url' => '']];
        yield 'bad org type' => [['org_type' => 'Company']];
        yield 'bad timezone' => [['timezone' => 'Mars/Base']];
        yield 'empty name' => [['name' => '']];
        yield 'bad logo' => [['logo' => 'not a url']];
        yield 'bad profile link' => [['same_as' => "https://ok.example\nnope"]];
    }

    /** @param array<string, string> $over */
    #[\PHPUnit\Framework\Attributes\DataProvider('badSettings')]
    public function testInvalidSettingsAreRefusedAndNothingChanges(array $over): void
    {
        $before = (string) file_get_contents($this->fx->content . '/settings.json');
        $this->anon()->get('/about');
        $r = $this->http->postWithToken('/admin/cms/settings/save', $this->settingsForm($over));
        self::assertSame(422, $r->status);
        self::assertStringContainsString('Nothing was saved', $r->body);
        self::assertSame($before, (string) file_get_contents($this->fx->content . '/settings.json'));
        self::assertSame('HIT', $this->cacheState($this->fx, '/about'), 'a refused save must not purge');
    }

    public function testSettingsFormEscapesStoredValuesAndPreservesPersonType(): void
    {
        $r = $this->http->postWithToken('/admin/cms/settings/save', $this->settingsForm(['name' => '"><script>alert(1)</script>', 'org_type' => 'Person']));
        self::assertSame(302, $r->status);
        $page = $this->http->get('/admin/cms/settings');
        self::assertStringNotContainsString('<script>alert(1)</script>', $page->body);
        self::assertStringContainsString('&lt;script&gt;', $page->body);
        self::assertMatchesRegularExpression('~<option value="Person" selected>~', $page->body);
    }

    public function testSettingsFormClassStripsEmptyOptionalKeys(): void
    {
        [$out, $errors] = SettingsForm::apply(['logo' => 'https://old.test/l.png', 'name' => 'A'], $this->settingsForm(['logo' => '', 'org_name' => '']));
        self::assertSame([], $errors);
        self::assertArrayNotHasKey('logo', $out);
        self::assertArrayNotHasKey('org_name', $out);
    }

    // CSV and members

    public function testCsvCellsAreQuotedAndFormulaPrefixesNeutralized(): void
    {
        foreach (['=1+1', '+1', '-1', '@SUM(A1)', "\tx", "\rx"] as $evil) {
            self::assertSame('"\'' . $evil . '"', Csv::cell($evil), 'neutralize ' . json_encode($evil));
        }
        self::assertSame('"a,b"', Csv::cell('a,b'));
        self::assertSame('"say ""hi"""', Csv::cell('say "hi"'));
        self::assertSame("\"two\nlines\"", Csv::cell("two\nlines"));
        self::assertSame('""', Csv::cell(''));
        self::assertSame('"safe=ok"', Csv::cell('safe=ok'));
        self::assertSame("\"a\",\"b\"\r\n", Csv::row(['a', 'b']));
    }

    private function member(string $email, string $source = 'footer', string $at = '2026-10-01 10:00:00'): void
    {
        $this->fx->pdo()->prepare('INSERT INTO members (email, source, ip, created_at) VALUES (?, ?, ?, ?)')->execute([$email, $source, '203.0.113.9', $at]);
    }

    public function testMembersExportIsAnEscapedCsvDownloadWithoutIps(): void
    {
        $this->member('a@example.test');
        $this->member('=cmd|x@example.test', 'a "quoted", source', '2026-10-02 10:00:00');
        $r = $this->http->get('/admin/cms/members/export');
        self::assertSame(200, $r->status);
        self::assertStringStartsWith('text/csv', (string) $r->headers['Content-Type']);
        self::assertStringContainsString('attachment', (string) $r->headers['Content-Disposition']);
        self::assertStringContainsString("\"email\",\"source\",\"created_at\"\r\n", $r->body);
        self::assertStringContainsString("\"'=cmd|x@example.test\",\"a \"\"quoted\"\", source\"", $r->body);
        self::assertStringNotContainsString('203.0.113.9', $r->body);
    }

    public function testMembersListEscapesAndCountsAndRequiresAdmin(): void
    {
        $this->member('<b>x</b>@example.test');
        $page = $this->http->get('/admin/cms/members');
        self::assertStringContainsString('1 member', $page->body);
        self::assertStringNotContainsString('<b>x</b>', $page->body);
        self::assertSame(404, $this->anon()->get('/admin/cms/members')->status);
        self::assertSame(404, $this->anon()->get('/admin/cms/members/export')->status);
    }

    public function testMembersTableIsCreatedIfAbsentAndSurvivesARebuild(): void
    {
        $pdo = $this->fx->pdo();
        $pdo->exec('DROP TABLE members');
        ContentDb::migrate($pdo);
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM members')->fetchColumn());
        $this->member('keep@example.test');
        $this->fx->indexer()->rebuild();
        self::assertSame(['keep@example.test'], $pdo->query('SELECT email FROM members')->fetchAll(\PDO::FETCH_COLUMN));
    }

    // Authors

    public function testAuthorEditPreservesOtherMetaAndBody(): void
    {
        $r = $this->http->get('/admin/cms/authors/edit/danilo');
        self::assertSame(200, $r->status);
        self::assertStringContainsString('Writes things', $r->body);
        $hash = $this->hiddenValue($r->body, 'file_hash');
        $save = $this->http->postWithToken('/admin/cms/authors/update/danilo', ['name' => 'Danilo S', 'bio' => '', 'url' => 'https://example.org', 'file_hash' => $hash]);
        self::assertSame(302, $save->status);
        $raw = (string) file_get_contents($this->fx->content . '/authors/danilo.md');
        self::assertStringContainsString('name: Danilo S', $raw);
        self::assertStringNotContainsString('bio:', $raw);
        self::assertStringContainsString('About.', $raw);
        self::assertStringContainsString('https://example.org', $raw);
    }

    public function testAuthorEditReportsAStaleHashAsAConflict(): void
    {
        $r = $this->http->postWithToken('/admin/cms/authors/update/danilo', ['name' => 'X', 'file_hash' => str_repeat('0', 64)]);
        self::assertSame(409, $r->status);
        self::assertStringNotContainsString('name: X', (string) file_get_contents($this->fx->content . '/authors/danilo.md'));
    }

    public function testAuthorEditValidatesAndUnknownAuthorIs404(): void
    {
        self::assertSame(422, $this->http->postWithToken('/admin/cms/authors/update/danilo', ['name' => '', 'url' => 'nope'])->status);
        self::assertSame(404, $this->http->get('/admin/cms/authors/edit/nobody')->status);
        self::assertSame(404, $this->http->postWithToken('/admin/cms/authors/update/nobody', ['name' => 'x'])->status);
        self::assertSame(404, $this->http->postWithToken('/admin/cms/authors/delete/nobody')->status);
    }

    public function testDeleteIsRefusedWhileAPostNamesTheAuthor(): void
    {
        $r = $this->http->postWithToken('/admin/cms/authors/delete/danilo');
        self::assertSame(302, $r->status);
        self::assertStringContainsString('refused=1', (string) $r->headers['Location']);
        self::assertFileExists($this->fx->content . '/authors/danilo.md');
        self::assertStringContainsString('still has posts', $this->follow($this->http, $r)->body);
        self::assertSame(0, (int) $this->fx->pdo()->query("SELECT COUNT(*) FROM revisions WHERE reason = 'delete'")->fetchColumn());
    }

    public function testDeleteSucceedsForAnAuthorWithNoPostsAndKeepsHistory(): void
    {
        $r = $this->http->postWithToken('/admin/cms/authors/delete/quiet');
        self::assertStringContainsString('done=deleted', (string) $r->headers['Location']);
        self::assertFileDoesNotExist($this->fx->content . '/authors/quiet.md');
        self::assertSame(0, (int) $this->fx->pdo()->query("SELECT COUNT(*) FROM authors WHERE id = 'quiet'")->fetchColumn());
        self::assertSame(1, (int) $this->fx->pdo()->query("SELECT COUNT(*) FROM revisions WHERE path = 'authors/quiet.md' AND reason = 'delete'")->fetchColumn());
    }

    private function hiddenValue(string $html, string $name): string
    {
        self::assertSame(1, preg_match('~name="' . preg_quote($name, '~') . '" value="([^"]*)"~', $html, $m), "hidden $name");
        return html_entity_decode($m[1]);
    }

    // Pages and docs

    public function testListShowsPagesAndDocsAndFilters(): void
    {
        $all = $this->http->get('/admin/cms/content');
        foreach (['About', 'Hidden Page', 'Install', 'Configure', 'CLI'] as $t) {
            self::assertStringContainsString($t, $all->body);
        }
        self::assertStringNotContainsString('Alpha', $all->body);
        $docs = $this->http->get('/admin/cms/content', ['type' => 'docs']);
        self::assertStringContainsString('Install', $docs->body);
        self::assertStringNotContainsString('Hidden Page', $docs->body);
    }

    public function testCreateAPageEditPublishAndSeeItLive(): void
    {
        $r = $this->http->postWithToken('/admin/cms/content/create', ['type' => 'page', 'title' => 'Contact Us', 'section' => '', 'order' => '']);
        self::assertSame(302, $r->status);
        self::assertStringStartsWith('/admin/cms/content/edit/pages/contact-us', (string) $r->headers['Location']);
        self::assertSame(404, $this->anon()->get('/contact-us')->status);

        $edit = $this->follow($this->http, $r);
        self::assertSame(200, $edit->status);
        $hash = $this->hiddenValue($edit->body, 'file_hash');
        $form = $this->pform(['title' => 'Contact Us', 'original_title' => 'Contact Us', 'slug' => 'contact-us', 'body' => "Write to us.\n", 'file_hash' => $hash]);
        self::assertSame(302, $this->http->postWithToken('/admin/cms/content/publish/pages/contact-us', $form)->status);
        $live = $this->anon()->get('/contact-us');
        self::assertSame(200, $live->status);
        self::assertStringContainsString('Write to us.', $live->body);
    }

    public function testPublishGateStillAppliesToPages(): void
    {
        $r = $this->http->postWithToken('/admin/cms/content/create', ['type' => 'page', 'title' => 'Gate Test']);
        $this->follow($this->http, $r);
        $form = $this->pform(['title' => 'Gate Test', 'original_title' => 'Gate Test', 'slug' => 'gate-test', 'summary' => '', 'author' => '']);
        $pub = $this->http->postWithToken('/admin/cms/content/publish/pages/gate-test', $form);
        self::assertSame(422, $pub->status);
        self::assertSame(404, $this->anon()->get('/gate-test')->status);
    }

    public function testCreateADocsPageWithSectionAndOrderThenPublish(): void
    {
        $r = $this->http->postWithToken('/admin/cms/content/create', ['type' => 'docs', 'title' => 'Deploying', 'section' => 'guide', 'order' => '3']);
        self::assertStringStartsWith('/admin/cms/content/edit/guide/deploying', (string) $r->headers['Location']);
        $raw = (string) file_get_contents($this->fx->content . '/docs/guide/deploying.md');
        self::assertStringContainsString('section: guide', $raw);
        self::assertStringContainsString('order: 3', $raw);
        $edit = $this->follow($this->http, $r);
        self::assertStringContainsString('name="docs_section"', $edit->body);
        $hash = $this->hiddenValue($edit->body, 'file_hash');
        $form = $this->pform(['title' => 'Deploying', 'original_title' => 'Deploying', 'slug' => 'deploying', 'docs_section' => 'guide', 'docs_order' => '3', 'file_hash' => $hash]);
        self::assertSame(302, $this->http->postWithToken('/admin/cms/content/publish/guide/deploying', $form)->status);
        self::assertSame(200, $this->anon()->get('/docs/guide/deploying')->status);
    }

    public function testDocsEditorRefusesANonNumericOrder(): void
    {
        $this->http->postWithToken('/admin/cms/content/create', ['type' => 'docs', 'title' => 'Order Test', 'section' => 'guide', 'order' => '9']);
        $form = $this->pform(['title' => 'Order Test', 'original_title' => 'Order Test', 'slug' => 'order-test', 'docs_section' => 'guide', 'docs_order' => 'first']);
        $r = $this->http->postWithToken('/admin/cms/content/publish/guide/order-test', $form);
        self::assertSame(422, $r->status);
    }

    public function testCreateValidatesTypeSectionAndOrder(): void
    {
        foreach ([
            ['type' => 'post', 'title' => 'x'],
            ['type' => 'page', 'title' => '!!!'],
            ['type' => 'docs', 'title' => 'x', 'section' => 'Bad Section', 'order' => '1'],
            ['type' => 'docs', 'title' => 'x', 'section' => 'pages', 'order' => '1'],
            ['type' => 'docs', 'title' => 'x', 'section' => 'guide', 'order' => 'one'],
        ] as $in) {
            self::assertSame(422, $this->http->postWithToken('/admin/cms/content/create', $in)->status, json_encode($in));
        }
        self::assertFileDoesNotExist($this->fx->content . '/pages/x.md');
    }

    public function testCreateNeverOverwritesAnExistingFile(): void
    {
        $this->http->postWithToken('/admin/cms/content/create', ['type' => 'page', 'title' => 'About']);
        self::assertStringContainsString('About page with a zebra.', (string) file_get_contents($this->fx->content . '/pages/about.md'));
        self::assertFileExists($this->fx->content . '/pages/about-2.md');
    }

    public function testPageHistoryAndRestore(): void
    {
        $edit = $this->http->get('/admin/cms/content/edit/pages/hidden');
        $hash = $this->hiddenValue($edit->body, 'file_hash');
        $form = $this->pform(['title' => 'Hidden Page', 'original_title' => 'Hidden Page', 'slug' => 'hidden-page', 'body' => "Changed text.\n", 'file_hash' => $hash]);
        self::assertSame(302, $this->http->postWithToken('/admin/cms/content/save/pages/hidden', $form)->status);
        self::assertStringContainsString('Changed text.', (string) file_get_contents($this->fx->content . '/pages/hidden.md'));
        self::assertSame(200, $this->http->get('/admin/cms/content/history/pages/hidden')->status);
        $id = (int) $this->fx->pdo()->query("SELECT id FROM revisions WHERE path = 'pages/hidden.md'")->fetchColumn();
        self::assertGreaterThan(0, $id);
        $r = $this->http->postWithToken('/admin/cms/content/restore/pages/hidden', ['revision' => (string) $id]);
        self::assertSame(302, $r->status);
        self::assertStringContainsString('Hidden.', (string) file_get_contents($this->fx->content . '/pages/hidden.md'));
        self::assertStringNotContainsString('Changed text.', (string) file_get_contents($this->fx->content . '/pages/hidden.md'));
        self::assertSame(1, (int) $this->fx->pdo()->query("SELECT COUNT(*) FROM revisions WHERE path = 'pages/hidden.md' AND reason = 'restore'")->fetchColumn());
    }

    public function testNewScreensAreHiddenFromStrangersAndEscape(): void
    {
        foreach (['/admin/cms/content', '/admin/cms/content/new', '/admin/cms/settings', '/admin/cms/authors/edit/danilo'] as $path) {
            self::assertSame(404, $this->anon()->get($path)->status, $path);
        }
        $r = $this->http->postWithToken('/admin/cms/content/create', ['type' => 'docs', 'title' => '<i>x</i>', 'section' => '"><b>', 'order' => 'x']);
        self::assertSame(422, $r->status);
        self::assertStringNotContainsString('"><b>', $r->body);
        self::assertStringNotContainsString('<i>x</i>', $r->body);
    }
}
