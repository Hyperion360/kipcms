<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Export\LocalDestination;
use Kip\Cms\Exporter;
use Kip\Cms\Redirects;
use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

/** Opt-in static extras: alias pages for hosts without a _redirects file, and the client-side search script. */
final class StaticFallbackTest extends TestCase
{
    private Fixture $fx;
    private string $out;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
        $this->out = $this->fx->root . '/dist';
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function exporter(bool $aliases = false, bool $search = false): Exporter
    {
        return new Exporter($this->fx->pdo(), new Redirects($this->fx->pdo()), Exporter::kernelRenderer($this->fx->app(false)), '', '', $aliases, $search);
    }

    private function read(string $t): string
    {
        return (string) file_get_contents($this->out . '/' . $t);
    }

    public function testNothingExtraIsWrittenByDefault(): void
    {
        (new Redirects($this->fx->pdo()))->put('/old-one', '/blog/alpha');
        $this->exporter()->build(new LocalDestination($this->out));
        self::assertFileDoesNotExist($this->out . '/old-one/index.html');
        self::assertFileDoesNotExist($this->out . '/kip-search.js');
        self::assertStringNotContainsString('<script src=', $this->read('search/index.html'));
    }

    public function testAliasPagesRefreshToTheTargetAndEscapeEverything(): void
    {
        $r = new Redirects($this->fx->pdo());
        $r->put('/old-one', '/blog/alpha');
        $r->put('/old-two', '/about?x="><script>alert(1)</script>#a&b');
        $r->put('/old/deep', '/blog/beta', 302);
        $this->exporter(aliases: true)->build(new LocalDestination($this->out));
        $one = $this->read('old-one/index.html');
        self::assertStringContainsString('<meta http-equiv="refresh" content="0; url=/blog/alpha">', $one);
        self::assertStringContainsString('<link rel="canonical" href="/blog/alpha">', $one);
        self::assertStringContainsString('<meta name="robots" content="noindex">', $one);
        self::assertStringContainsString('<a href="/blog/alpha">', $one);
        self::assertSame($one, $this->read('old-one/index.html'));
        $two = $this->read('old-two/index.html');
        self::assertStringNotContainsString('<script', $two);
        self::assertStringNotContainsString('"><', $two);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;', $two);
        self::assertFileExists($this->out . '/old/deep/index.html');
    }

    public function testAnAliasNeverOverwritesALivePageOrLeavesTheOutputDirectory(): void
    {
        $pdo = $this->fx->pdo();
        $pdo->exec("INSERT INTO redirects (from_path, to_path, status, reason, created_at) VALUES ('/about', '/blog/alpha', 301, 'x', '2026-01-01T00:00:00Z')");
        $pdo->exec("INSERT INTO redirects (from_path, to_path, status, reason, created_at) VALUES ('/a/../../escape', '/blog/alpha', 301, 'x', '2026-01-01T00:00:00Z')");
        $pdo->exec("INSERT INTO redirects (from_path, to_path, status, reason, created_at) VALUES ('/blog', '/blog/alpha', 301, 'x', '2026-01-01T00:00:00Z')");
        $report = $this->exporter(aliases: true)->build(new LocalDestination($this->out));
        self::assertStringNotContainsString('refresh', $this->read('about/index.html'));
        self::assertStringNotContainsString('refresh', $this->read('blog/index.html'));
        self::assertFileDoesNotExist($this->fx->root . '/escape/index.html');
        self::assertFileDoesNotExist($this->out . '/../escape/index.html');
        self::assertNotEmpty(array_filter($report->warnings, static fn(string $w): bool => str_contains($w, '/a/../../escape')));
    }

    public function testClientSearchAddsOneScriptAndANoJavascriptNote(): void
    {
        $this->exporter(search: true)->build(new LocalDestination($this->out));
        $page = $this->read('search/index.html');
        self::assertSame(1, substr_count($page, '<script src='));
        self::assertStringContainsString('<script src="/kip-search.js" defer></script>', $page);
        self::assertStringContainsString('<a href="/search-without-javascript.html">', $page);
        $js = $this->read('kip-search.js');
        self::assertStringNotContainsString('innerHTML', $js);
        self::assertStringContainsString('textContent', $js);
        self::assertStringContainsString('data-index', $js);
        self::assertStringContainsString('data-index="/search-index.json"', $page);
        self::assertStringContainsString('<h1>', $this->read('search-without-javascript.html'));
        // Only the search page carries the script.
        self::assertStringNotContainsString('<script src=', $this->read('index.html'));
    }
}
