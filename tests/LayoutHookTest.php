<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\App;
use Kip\Cms\Site\Site;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** A host app renders KipCMS content inside its own layout through the `layout` option. */
final class LayoutHookTest extends TestCase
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

    /** @param array<string, mixed> $options */
    private function client(array $options): TestClient
    {
        $app = new App($this->fx->config(false));
        Site::mount($app, $options);
        return new TestClient($app);
    }

    public function testThePageArrayCarriesThePageTitleAndSiteNameSeparately(): void
    {
        $seen = [];
        $c = $this->client(['layout' => static function (array $page) use (&$seen): string {
            $seen[$page['path']] = $page;
            return '<html><body>' . $page['body'] . '</body></html>';
        }]);
        $expect = ['/blog/alpha' => 'Alpha', '/blog' => '', '/' => '', '/about' => 'About', '/tag/cms' => 'Tag: cms',
            '/search' => 'Search', '/docs/guide/install' => 'Install', '/nope-nope' => 'Not Found'];
        foreach ($expect as $path => $pageTitle) {
            $c->get($path);
            self::assertArrayHasKey($path, $seen, $path);
            $p = $seen[$path];
            self::assertSame(['page' => $pageTitle, 'site' => 'Demo Site'], $p['title_parts'], $path);
            self::assertSame($pageTitle === '' ? 'Demo Site' : "$pageTitle | Demo Site", $p['title'], "$path keeps the joined title");
        }
    }

    public function testHostLayoutWrapsEveryContentPage(): void
    {
        $seen = [];
        $c = $this->client(['layout' => static function (array $page) use (&$seen): string {
            $seen[] = $page;
            $links = '';
            foreach ($page['nav'] as $item) {
                $links .= '<a href="' . $item['href'] . '"' . ($item['current'] ? ' class="on"' : '') . '>' . $item['label'] . '</a>';
            }
            return "<html lang=\"{$page['lang']}\"><head><title>{$page['title']}</title>{$page['head']}</head>"
                . "<body class=\"host\"><nav>$links</nav><main>{$page['body']}</main>{$page['beacon']}</body></html>";
        }]);

        foreach (['/blog/alpha' => 'Alpha | Demo Site', '/blog' => 'Demo Site', '/about' => 'About | Demo Site',
            '/docs/guide/install' => 'Install | Demo Site', '/search' => 'Search | Demo Site', '/tag/cms' => 'Tag: cms | Demo Site',
            '/author/danilo' => 'Danilo | Demo Site', '/nope-nope' => 'Not Found | Demo Site'] as $path => $title) {
            $body = $c->get($path)->body;
            self::assertStringContainsString('<body class="host">', $body, $path);
            self::assertStringContainsString("<title>$title</title>", $body, $path);
            self::assertStringNotContainsString('<header class="site-head">', $body, "$path: the package layout is not used");
            self::assertSame(1, substr_count($body, '<html'), $path);
        }
        $post = $c->get('/blog/alpha')->body;
        self::assertStringContainsString('<link rel="canonical" href="https://example.test/blog/alpha">', $post);
        self::assertStringContainsString('<article>', $post);
        self::assertStringContainsString('<a href="/blog" class="on">Blog</a>', $post);
        self::assertStringContainsString('<a href="/docs">Docs</a>', $post);
        self::assertStringNotContainsString('<script src', $post, 'no script unless analytics is on');
        $last = $seen[0];
        foreach (['title', 'title_parts', 'head', 'body', 'nav', 'site', 'lang', 'path', 'beacon', 'urls', 'stylesheet'] as $key) {
            self::assertArrayHasKey($key, $last);
        }
    }

    public function testWithoutTheOptionTheDefaultLayoutIsUnchanged(): void
    {
        $body = $this->client([])->get('/blog/alpha')->body;
        self::assertStringContainsString('<header class="site-head">', $body);
        self::assertStringContainsString('<a href="/blog" aria-current="page">Blog</a>', $body);
    }

    public function testErrorsStayInsideTheHostLayoutToo(): void
    {
        $c = $this->client(['layout' => static fn(array $p): string => '<div class="host">' . $p['body'] . '</div>']);
        $res = $c->get('/blog/does-not-exist');
        self::assertSame(404, $res->status);
        self::assertStringStartsWith('<div class="host">', $res->body);
    }

    public function testALayoutThatIsNotCallableIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->client(['layout' => 'nope-not-a-function']);
    }
}
