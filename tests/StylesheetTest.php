<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Export\LocalDestination;
use Kip\Cms\Exporter;
use Kip\Cms\Redirects;
use Kip\Cms\Site\Stylesheet;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class StylesheetTest extends TestCase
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

    /** @return array<string, string> response headers with lowercase names */
    private function headers(\Kip\Http\Response $r): array
    {
        $out = [];
        foreach ($r->headers as $k => $v) {
            $out[strtolower((string) $k)] = is_array($v) ? implode(', ', $v) : (string) $v;
        }
        return $out;
    }

    public function testTheStylesheetIsServedAsCssAndCachedForADay(): void
    {
        $r = (new TestClient($this->fx->app(false)))->get('/assets/kipcms.css');
        self::assertSame(200, $r->status);
        self::assertSame(Stylesheet::css(), $r->body);
        $h = $this->headers($r);
        self::assertSame('text/css; charset=utf-8', $h['content-type']);
        self::assertSame('public, max-age=86400', $h['cache-control']);
    }

    public function testTheDefaultLayoutLinksTheVersionedStylesheetAndInlinesNoStyle(): void
    {
        $body = (new TestClient($this->fx->app(false)))->get('/')->body;
        self::assertStringContainsString('<link rel="stylesheet" href="/assets/kipcms.css?v=' . Stylesheet::version() . '">', $body);
        self::assertStringNotContainsString('<style', $body);
    }

    public function testTheRouteCanBeTurnedOffAndTheLinkGoesWithIt(): void
    {
        $app = $this->fx->app(false, ['cms' => ['routes' => ['stylesheet' => false]]]);
        $c = new TestClient($app);
        self::assertStringNotContainsString('rel="stylesheet"', $c->get('/')->body);
        self::assertNotSame('text/css; charset=utf-8', $this->headers($c->get('/assets/kipcms.css'))['content-type'] ?? '');
    }

    public function testTheStaticExportShipsTheSameStylesheetBytesAndLink(): void
    {
        $app = $this->fx->app(false);
        $out = $this->fx->root . '/dist';
        $exporter = new Exporter($this->fx->pdo(), new Redirects($this->fx->pdo()), Exporter::kernelRenderer($app));
        $exporter->build(new LocalDestination($out));
        self::assertSame(Stylesheet::css(), file_get_contents($out . '/assets/kipcms.css'));
        $dynamic = (new TestClient($app))->get('/')->body;
        self::assertSame($dynamic, file_get_contents($out . '/index.html'));
    }

    public function testTheStylesheetKeepsTheSharedKipTokensAndNeedsNoScriptOrFonts(): void
    {
        $css = Stylesheet::css();
        foreach (['--bg:#f8f7f3', '--accent:#1f4f42', '--serif:', 'prefers-color-scheme: dark'] as $needle) {
            self::assertStringContainsString($needle, $css);
        }
        self::assertDoesNotMatchRegularExpression('~@import|@font-face|url\(~', $css);
    }
}
