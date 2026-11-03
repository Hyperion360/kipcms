<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\App;
use Kip\Cms\Site\Site;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class MountOptionsTest extends TestCase
{
    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->write('authors/danilo.md', "---\nname: Danilo\n---\nAbout.\n");
        $this->fx->write('posts/2026-01-01-hello.md', $this->fx->post('Hello', '2026-01-01T09:00:00Z', "tags: [alpha, beta]\n"));
        $this->fx->reindex();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @param array<string, mixed> $options */
    private function client(array $options): TestClient
    {
        $app = new App($this->fx->config(false));
        Site::mount($app, $options);
        return new TestClient($app);
    }

    public function testAdminFalseRegistersNoAdminRoutesAndAnswersLikeAnyUnknownPath(): void
    {
        $c = $this->client(['admin' => false]);
        $unknown = $c->get('/no-such-page-here');
        self::assertSame(404, $unknown->status);
        foreach (['/admin', '/admin/cms', '/admin/cms/posts', '/admin/cms/settings', '/auth/login'] as $path) {
            $r = $c->get($path);
            self::assertSame(404, $r->status, $path);
            self::assertSame(self::strip($unknown->body, '/no-such-page-here'), self::strip($r->body, $path), "$path answers like any unknown path");
        }
        self::assertSame(404, $c->post('/admin/cms/posts/create', [])->status);
        self::assertSame(200, $c->get('/blog/hello')->status, 'the public site is untouched');
    }

    public function testAdminStaysOnByDefaultAndWithACallable(): void
    {
        self::assertNotSame(404, $this->client([])->get('/auth/login')->status);
        self::assertNotSame(404, $this->client(['admin' => static fn($s): ?string => null])->get('/auth/login')->status);
    }

    public function testAdminMustBeACallableOrFalse(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Site::mount(new App($this->fx->config(false)), ['admin' => true]);
    }

    public function testTagsShowAsPlainChipsWhenTheTagRouteIsOffByDefault(): void
    {
        $body = $this->client(['routes' => ['tag' => false]])->get('/blog/hello')->body;
        self::assertStringContainsString('class="tags"', $body);
        self::assertStringNotContainsString('href="/tag/', $body);
    }

    public function testShowTagsFalseHidesTheTagLineOnPosts(): void
    {
        $body = $this->client(['routes' => ['tag' => false], 'show_tags' => false])->get('/blog/hello')->body;
        self::assertStringNotContainsString('class="tags"', $body);
        self::assertStringNotContainsString('tags-label', $body);
        self::assertStringContainsString('Hello', $body);
    }

    public function testShowTagsDefaultsToOnAndMustBeABoolean(): void
    {
        self::assertStringContainsString('href="/tag/alpha"', $this->client([])->get('/blog/hello')->body);
        $this->expectException(\InvalidArgumentException::class);
        new \Kip\Cms\Site\Urls(['show_tags' => 'no']);
    }

    private static function strip(string $body, string $path): string
    {
        return str_replace($path, '[path]', $body);
    }
}
