<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Admin\Routes;
use Kip\Cms\Document;
use Kip\Cms\Tests\Support\AdminHelpers;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** The whole first-run story, starting from a site with no content files at all. */
final class AdminFlowTest extends TestCase
{
    use AdminHelpers;

    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    public function testFromAnEmptySiteToALivePublishedPost(): void
    {
        $http = $this->admin($this->fx);

        // Nothing exists yet.
        $list = $http->get('/admin/cms/posts');
        self::assertSame(200, $list->status);
        self::assertStringContainsString('No posts here yet', $list->body);
        self::assertSame(404, (new TestClient($this->fx->app()))->get('/blog/hello-world')->status);

        // A new draft.
        $created = $http->postWithToken('/admin/cms/posts/create', ['title' => 'Hello World']);
        self::assertSame(302, $created->status);
        $stem = $this->stemOf($created);
        self::assertStringEndsWith('-hello-world', $stem);
        $file = $this->fx->content . "/posts/$stem.md";
        self::assertSame('draft', Document::load($file)->meta['status']);
        $edit = $this->follow($http, $created);
        self::assertSame(200, $edit->status);
        self::assertStringContainsString('Draft created.', $edit->body);
        self::assertStringContainsString('No authors yet', $edit->body);
        self::assertSame(404, (new TestClient($this->fx->app()))->get('/blog/hello-world')->status);

        // Publishing now fails on two rules at once, and writes nothing.
        $before = file_get_contents($file);
        $bad = $http->postWithToken("/admin/cms/posts/publish/$stem", $this->form(['summary' => '', 'author' => '']));
        self::assertSame(422, $bad->status);
        self::assertStringContainsString('KIP_E_SUMMARY_REQUIRED', $bad->body);
        self::assertStringContainsString('KIP_E_AUTHOR_REQUIRED', $bad->body);
        self::assertStringContainsString('2 problems to fix first', $bad->body);
        self::assertStringContainsString('Hint:', $bad->body);
        self::assertSame($before, file_get_contents($file));

        // The first author, made through the minimal form.
        $author = $http->postWithToken('/admin/cms/authors/create', ['id' => 'jane', 'name' => 'Jane Doe', 'bio' => '', 'url' => '']);
        self::assertSame(302, $author->status);
        self::assertSame('Jane Doe', Document::load($this->fx->content . '/authors/jane.md')->meta['name']);
        self::assertStringContainsString('Jane Doe', $http->get('/admin/cms/authors')->body);
        self::assertStringContainsString('value="jane"', $http->get("/admin/cms/posts/edit/$stem")->body);

        // Save as a draft first: lenient, stays a draft, not public.
        $saved = $http->postWithToken("/admin/cms/posts/save/$stem", $this->form());
        self::assertSame(302, $saved->status);
        $doc = Document::load($file);
        self::assertSame('draft', $doc->meta['status']);
        self::assertSame('jane', $doc->meta['author']);
        self::assertSame(['cms', 'tips'], $doc->meta['tags']);
        self::assertArrayNotHasKey('published_at', $doc->meta);
        self::assertSame(404, (new TestClient($this->fx->app()))->get('/blog/hello-world')->status);

        // Publish for real.
        $pub = $http->postWithToken("/admin/cms/posts/publish/$stem", $this->form());
        self::assertSame(302, $pub->status);
        $live = Document::load($file);
        self::assertSame('published', $live->meta['status']);
        self::assertIsString($live->meta['published_at']);
        self::assertIsString($live->meta['updated_at']);
        self::assertStringContainsString('Published.', $this->follow($http, $pub)->body);

        // It is live, and the page cache was purged by the writes above.
        self::assertSame('MISS', $this->cacheState($this->fx, '/blog/hello-world'));
        self::assertSame('HIT', $this->cacheState($this->fx, '/blog/hello-world'));
        $page = (new TestClient($this->fx->app()))->get('/blog/hello-world');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('First paragraph.', $page->body);
        self::assertStringContainsString('Hello World', (new TestClient($this->fx->app()))->get('/')->body);

        // Editing it again purges the cached page and shows the new text.
        $http->postWithToken("/admin/cms/posts/save/$stem", $this->form(['body' => "Second draft of the text.\n"]));
        self::assertSame('MISS', $this->cacheState($this->fx, '/blog/hello-world'));
        self::assertStringContainsString('Second draft of the text.', (new TestClient($this->fx->app()))->get('/blog/hello-world')->body);

        // The list reflects it, and history holds what each save replaced.
        $list = $http->get('/admin/cms/posts');
        self::assertStringContainsString('Hello World', $list->body);
        self::assertStringContainsString('Published (1)', $list->body);
        $reasons = array_column($this->fx->pdo()->query("SELECT reason FROM revisions WHERE path = 'posts/$stem.md' ORDER BY id")->fetchAll(), 'reason');
        self::assertSame(['save', 'publish', 'save'], $reasons);
    }

    public function testEveryPostRouteRefusesATokenlessRequestAndHidesFromStrangers(): void
    {
        $admin = $this->admin($this->fx);
        foreach (Routes::POST as $path) {
            self::assertSame(403, $admin->post($path, ['title' => 'x'])->status, "tokenless $path");
            self::assertSame(404, (new TestClient($this->fx->app()))->post($path, [])->status, "anonymous POST $path");
            self::assertSame(404, (new TestClient($this->fx->app()))->get($path)->status, "anonymous GET $path");
            self::assertSame(405, $admin->get($path)->status, "admin GET $path");
        }
        foreach (Routes::GET as $path) {
            self::assertSame(404, (new TestClient($this->fx->app()))->post($path, [])->status, "anonymous POST $path");
            self::assertSame(405, $admin->postWithToken($path)->status, "admin POST $path");
        }
        self::assertSame([], glob($this->fx->content . '/*/*.md') ?: []);
    }

    public function testAWrongTokenIsRefusedToo(): void
    {
        $admin = $this->admin($this->fx);
        $admin->csrfToken();
        self::assertSame(403, $admin->post('/admin/cms/posts/create', ['title' => 'x', '_token' => 'nope'])->status);
        self::assertSame([], glob($this->fx->content . '/posts/*.md') ?: []);
    }

    public function testAnEmptyTitleIsRefusedOnCreate(): void
    {
        $r = $this->admin($this->fx)->postWithToken('/admin/cms/posts/create', ['title' => '  !!  ']);
        self::assertSame(422, $r->status);
        self::assertStringContainsString('at least one letter or number', $r->body);
    }

    public function testTwoPostsWithTheSameTitleOnTheSameDayGetDifferentFiles(): void
    {
        $http = $this->admin($this->fx);
        $a = $this->stemOf($http->postWithToken('/admin/cms/posts/create', ['title' => 'Same']));
        $b = $this->stemOf($http->postWithToken('/admin/cms/posts/create', ['title' => 'Same']));
        self::assertNotSame($a, $b);
        self::assertStringEndsWith('-same-2', $b);
    }

    public function testAuthorFormRejectsBadInputAndDuplicates(): void
    {
        $http = $this->admin($this->fx);
        foreach ([['id' => 'Bad Id', 'name' => 'X'], ['id' => 'ok', 'name' => ''], ['id' => 'ok', 'name' => 'X', 'url' => 'javascript:alert(1)'], ['id' => '../x', 'name' => 'X']] as $in) {
            $r = $http->postWithToken('/admin/cms/authors/create', $in + ['bio' => '', 'url' => '']);
            self::assertSame(422, $r->status, json_encode($in));
        }
        self::assertSame([], glob($this->fx->content . '/authors/*.md') ?: []);
        self::assertSame(302, $http->postWithToken('/admin/cms/authors/create', ['id' => 'dup', 'name' => 'First', 'bio' => '', 'url' => ''])->status);
        $again = $http->postWithToken('/admin/cms/authors/create', ['id' => 'dup', 'name' => 'Second', 'bio' => '', 'url' => '']);
        self::assertSame(422, $again->status);
        self::assertStringContainsString('already exists', $again->body);
        self::assertSame('First', Document::load($this->fx->content . '/authors/dup.md')->meta['name']);
    }

    public function testListFiltersByStatusAndPaginates(): void
    {
        $this->fx->seed();
        $this->fx->reindex();
        $http = $this->admin($this->fx);
        $drafts = $http->get('/admin/cms/posts', ['status' => 'draft']);
        self::assertStringContainsString('Secret Draft', $drafts->body);
        self::assertStringNotContainsString('>Alpha<', $drafts->body);
        $all = $http->get('/admin/cms/posts');
        foreach (['Alpha', 'Beta', 'Gamma', 'Secret Draft', 'Coming Later'] as $t) {
            self::assertStringContainsString($t, $all->body);
        }
        self::assertStringNotContainsString('About this site', $all->body, 'pages are not posts');
        // Unknown status falls back to all.
        self::assertStringContainsString('Alpha', $http->get('/admin/cms/posts', ['status' => "x' OR 1=1"])->body);

        for ($i = 1; $i <= 22; $i++) {
            $this->fx->write(sprintf('posts/2026-09-%02d-bulk-%d.md', $i, $i), $this->fx->post("Bulk $i", sprintf('2026-09-%02dT09:00:00Z', $i)), 1_700_000_000);
        }
        $this->fx->reindex();
        $p1 = $http->get('/admin/cms/posts');
        self::assertStringContainsString('rel="next"', $p1->body);
        self::assertStringNotContainsString('rel="prev"', $p1->body);
        $p3 = $http->get('/admin/cms/posts', ['page' => '2']);
        self::assertStringContainsString('rel="prev"', $p3->body);
        self::assertSame(200, $http->get('/admin/cms/posts', ['page' => '99'])->status);
    }

    public function testEditingAnUnknownOrMalformedPostIs404(): void
    {
        $http = $this->admin($this->fx);
        self::assertSame(404, $http->get('/admin/cms/posts/edit/nope')->status);
        self::assertSame(404, $http->get('/admin/cms/posts/edit/..%2F..%2Fsettings')->status);
        self::assertSame(404, $http->postWithToken('/admin/cms/posts/save/nope', $this->form())->status);
    }

    public function testHostileInputIsEscapedEverywhere(): void
    {
        $http = $this->admin($this->fx);
        $http->postWithToken('/admin/cms/authors/create', ['id' => 'jane', 'name' => '<script>alert(1)</script>', 'bio' => '', 'url' => '']);
        $stem = $this->stemOf($http->postWithToken('/admin/cms/posts/create', ['title' => '"><img src=x onerror=alert(1)>a']));
        $http->postWithToken("/admin/cms/posts/save/$stem", $this->form(['title' => '"><img src=x onerror=alert(1)>a', 'body' => '</textarea><script>x()</script>', 'summary' => '<b>x</b>']));
        foreach (["/admin/cms/posts/edit/$stem", '/admin/cms/posts', '/admin/cms/authors'] as $path) {
            $body = $http->get($path)->body;
            self::assertStringNotContainsString('<script>alert', $body, $path);
            self::assertStringNotContainsString('<img src=x', $body, $path);
            self::assertStringNotContainsString('<script>x()', $body, $path);
        }
    }

    public function testRenamingAPublishedPostKeepsTheOldAddressAsAnAlias(): void
    {
        $http = $this->admin($this->fx);
        $http->postWithToken('/admin/cms/authors/create', ['id' => 'jane', 'name' => 'Jane', 'bio' => '', 'url' => '']);
        $stem = $this->stemOf($http->postWithToken('/admin/cms/posts/create', ['title' => 'Hello World']));
        $http->postWithToken("/admin/cms/posts/publish/$stem", $this->form());
        $http->postWithToken("/admin/cms/posts/save/$stem", $this->form(['slug' => 'renamed']));
        self::assertSame(['/blog/hello-world'], Document::load($this->fx->content . "/posts/$stem.md")->meta['aliases']);
    }
}
