<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Export\BuildException;
use Kip\Cms\Export\Delivery;
use Kip\Cms\Export\LocalDestination;
use Kip\Cms\Export\Page;
use Kip\Cms\Export\S3Destination;
use Kip\Cms\Exporter;
use Kip\Cms\Redirects;
use Kip\Cms\S3;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Cms\Tests\Support\RecordingTransport;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class BuildTest extends TestCase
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

    private function exporter(string $origin = '', string $assets = '', ?\Closure $render = null): Exporter
    {
        $app = $this->fx->app(false);
        return new Exporter($this->fx->pdo(), new Redirects($this->fx->pdo()), $render ?? Exporter::kernelRenderer($app), $origin, $assets);
    }

    private function read(string $target): string
    {
        return (string) file_get_contents($this->out . '/' . $target);
    }

    /** @return list<string> */
    private function tree(): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->out, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($this->out) + 1);
            if ($rel !== LocalDestination::MARKER) {
                $files[] = $rel;
            }
        }
        sort($files);
        return $files;
    }

    public function testEveryPublicRouteLandsByteIdenticalToTheDynamicRender(): void
    {
        $exporter = $this->exporter();
        $report = $exporter->build(new LocalDestination($this->out));
        $dynamic = new TestClient($this->fx->app());
        $checked = 0;
        foreach ($exporter->enumerate() as $page) {
            $target = Exporter::targetPath($page);
            $r = $dynamic->get($page->request(), $page->query);
            self::assertSame($page->expect, $r->status, $page->urlPath);
            self::assertFileExists($this->out . '/' . $target, $page->urlPath);
            self::assertSame($r->body, $this->read($target), "parity: {$page->urlPath}");
            $checked++;
        }
        self::assertSame([], array_values(array_diff(
            ['index.html', 'blog/index.html', 'blog/alpha/index.html', 'blog/beta/index.html', 'blog/gamma/index.html', 'about/index.html',
                'docs/index.html', 'docs/guide/install/index.html', 'docs/guide/config/index.html', 'docs/reference/cli/index.html', 'docs/reference/api/index.html',
                'docs/search/index.html', 'search/index.html', 'tag/cms/index.html', 'tag/seo/index.html', 'author/danilo/index.html',
                'sitemap.xml', 'rss.xml', 'robots.txt', '404.html', 'search-index.json', '_redirects', '_headers'],
            $this->tree()
        )), 'every expected file exists');
        self::assertSame(count($this->tree()), $report->total());
        self::assertFileExists($this->out . '/' . LocalDestination::MARKER, 'every real build leaves its marker');
        self::assertGreaterThanOrEqual(20, $checked);
        self::assertFileDoesNotExist($this->out . '/blog/secret-draft/index.html');
        self::assertFileDoesNotExist($this->out . '/hidden/index.html');
        self::assertFileDoesNotExist($this->out . '/404/index.html');
    }

    public function testTheFlat404IsTheDynamicNotFoundPage(): void
    {
        $this->exporter()->build(new LocalDestination($this->out));
        $miss = (new TestClient($this->fx->app()))->get('/page-not-found');
        self::assertSame(404, $miss->status);
        self::assertSame($miss->body, $this->read('404.html'));
        self::assertStringContainsString('<h1>Page Not Found</h1>', $this->read('404.html'));
    }

    public function testTargetPathIsPureAndRefusesUnsafePaths(): void
    {
        self::assertSame('index.html', Exporter::targetPath(new Page('/', 'html')));
        self::assertSame('page/3/index.html', Exporter::targetPath(new Page('/page/3', 'html')));
        self::assertSame('blog/page/2/index.html', Exporter::targetPath(new Page('/blog/page/2', 'html')));
        self::assertSame('index.html', Exporter::targetPath(new Page('/', 'html')));
        self::assertSame('docs/a/b/index.html', Exporter::targetPath(new Page('/docs/a/b', 'html')));
        self::assertSame('sitemap.xml', Exporter::targetPath(new Page('/sitemap.xml', 'file')));
        self::assertSame('404.html', Exporter::targetPath(new Page('/404', 'status', [], 404)));
        foreach (['/a/../b', '/a//b', '/a/./b', "/a\\b", "/a\x00b"] as $bad) {
            $refused = false;
            try {
                Exporter::targetPath(new Page($bad, 'html'));
            } catch (BuildException) {
                $refused = true;
            }
            self::assertTrue($refused, "accepted $bad");
        }
        $this->expectException(BuildException::class);
        Exporter::targetPath(new Page('/x', 'pdf'));
    }

    public function testListingsPaginateIntoPageDirectories(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->fx->write(sprintf('posts/2026-09-%02d-bulk-%d.md', $i, $i), $this->fx->post("Bulk $i", sprintf('2026-09-%02dT09:00:00Z', $i), "tags: [bulk]\n"));
        }
        $this->fx->reindex();
        $this->exporter()->build(new LocalDestination($this->out));
        // 28 published posts: three pages for the home feed, /blog, and the 25-post tag.
        foreach (['', 'blog/'] as $base) {
            foreach (['index.html', 'page/2/index.html', 'page/3/index.html'] as $f) {
                self::assertFileExists($this->out . '/' . $base . $f);
            }
            self::assertFileDoesNotExist($this->out . '/' . $base . 'page/4/index.html');
        }
        self::assertFileExists($this->out . '/tag/bulk/page/3/index.html');
        $dynamic = new TestClient($this->fx->app());
        // The views emit /page/N themselves, so the dynamic answer and the file are the same bytes.
        self::assertSame($dynamic->get('/tag/bulk/page/3')->body, $this->read('tag/bulk/page/3/index.html'));
        self::assertSame($dynamic->get('/page/2')->body, $this->read('page/2/index.html'));
        $mid = $this->read('tag/bulk/page/2/index.html');
        self::assertStringContainsString('<a rel="prev" href="/tag/bulk">Newer Posts</a>', $mid);
        self::assertStringContainsString('<a rel="next" href="/tag/bulk/page/3">Older Posts</a>', $mid);
        self::assertStringNotContainsString('?page=', $mid);
        self::assertStringContainsString('<a rel="prev" href="/">Newer Posts</a>', $this->read('page/2/index.html'));
        self::assertStringContainsString('<a rel="next" href="/page/3">Older Posts</a>', $this->read('page/2/index.html'));
        self::assertStringContainsString('<a rel="next" href="/blog/page/2">Older Posts</a>', $this->read('blog/index.html'));
        self::assertStringContainsString('href="/blog/page/2"', $dynamic->get('/blog')->body, 'the dynamic site emits the same links');
    }

    public function testRedirectsFileMatchesTheTableRowForRow(): void
    {
        $redirects = new Redirects($this->fx->pdo());
        $redirects->put('/old-one', '/blog/alpha', 301, 'moved');
        $redirects->put('/old-two', '/blog/beta', 302, 'test in flight');
        $redirects->put('/blog/was-here', '/about', 301, 'merged');
        $this->exporter()->build(new LocalDestination($this->out));
        $expected = [];
        foreach ($redirects->all() as $row) {
            $expected[] = "{$row['from_path']} {$row['to_path']} {$row['status']}";
        }
        self::assertCount(3, $expected);
        self::assertSame($expected, array_values(array_filter(explode("\n", $this->read('_redirects')))));
        self::assertSame('text/plain; charset=utf-8', Delivery::contentType('_redirects'));
    }

    public function testARedirectWhosePathHoldsAWildcardOrPlaceholderIsLeftOutWithAWarning(): void
    {
        $this->fx->pdo()->exec("INSERT INTO redirects (from_path, to_path, status, reason, created_at) VALUES
            ('/old/*', '/blog/alpha', 301, 'x', '2026-01-01T00:00:00Z'),
            ('/old/:slug', '/blog/alpha', 301, 'x', '2026-01-01T00:00:00Z'),
            ('/plain-old', '/blog/beta', 301, 'x', '2026-01-01T00:00:00Z')");
        $report = $this->exporter()->build(new LocalDestination($this->out));
        self::assertSame("/plain-old /blog/beta 301\n", $this->read('_redirects'));
        self::assertCount(2, array_filter($report->warnings, static fn(string $w): bool => str_contains($w, '_redirects') && (str_contains($w, '/old/*') || str_contains($w, '/old/:slug'))));
    }

    public function testARedirectShadowedByALivePageIsLeftOutWithAWarning(): void
    {
        // Written straight to the table: put() would refuse nothing here, but a live page wins dynamically.
        $this->fx->pdo()->exec("INSERT INTO redirects (from_path, to_path, status, reason, created_at) VALUES ('/about', '/blog/alpha', 301, 'x', '2026-01-01T00:00:00Z')");
        $exporter = $this->exporter();
        $report = $exporter->build(new LocalDestination($this->out));
        self::assertSame('', $this->read('_redirects'));
        self::assertNotEmpty(array_filter($report->warnings, static fn(string $w): bool => str_contains($w, '/about')));
    }

    public function testDuplicateTargetsFailBeforeAnythingRenders(): void
    {
        $this->fx->write('pages/blog.md', "---\ntitle: Blog Page\nslug: blog\ntype: page\nstatus: published\n---\nShadowed by the blog route.\n");
        $this->fx->reindex();
        $calls = 0;
        $exporter = $this->exporter(render: function (string $p, array $q) use (&$calls): array {
            $calls++;
            return ['status' => 200, 'body' => ''];
        });
        try {
            $exporter->build(new LocalDestination($this->out));
            self::fail('duplicate not detected');
        } catch (BuildException $e) {
            self::assertStringContainsString('KIP_E_BUILD_DUPLICATE', $e->getMessage());
            self::assertStringContainsString('blog/index.html', $e->getMessage());
        }
        self::assertSame(0, $calls, 'nothing renders when enumeration fails');
        self::assertDirectoryDoesNotExist($this->out);
    }

    public function testAGeneratedFileNameCannotBeTakenByARoute(): void
    {
        $this->expectException(BuildException::class);
        $this->exporter()->assertNoDuplicates([new Page('/_redirects', 'file')]);
    }

    public function testARepeatBuildSkipsEveryIdenticalFileAndTouchesNothing(): void
    {
        $exporter = $this->exporter();
        $first = $exporter->build(new LocalDestination($this->out));
        self::assertSame(0, $first->skipped);
        $stamp = filemtime($this->out . '/blog/alpha/index.html');
        touch($this->out . '/blog/alpha/index.html', 1_000_000_000);
        $second = $exporter->build(new LocalDestination($this->out));
        self::assertSame([], $second->written);
        self::assertSame($first->total(), $second->skipped);
        self::assertSame(1_000_000_000, filemtime($this->out . '/blog/alpha/index.html'), 'a skipped file keeps its mtime');
        self::assertGreaterThan(1_000_000_000, $stamp);
    }

    public function testAnEditRewritesOnlyTheFilesItChanged(): void
    {
        $exporter = $this->exporter();
        $exporter->build(new LocalDestination($this->out));
        $this->fx->write('posts/2026-10-28-beta.md', $this->fx->post('Beta', '2026-10-28T09:00:00Z', "tags: [cms]\n", "Second post, now edited.\n"), 1_700_000_900);
        $this->fx->reindex();
        $again = $this->exporter()->build(new LocalDestination($this->out));
        self::assertContains('blog/beta/index.html', $again->written);
        self::assertContains('search-index.json', $again->written);
        self::assertNotContains('blog/alpha/index.html', $again->written);
        self::assertNotContains('about/index.html', $again->written);
        self::assertStringContainsString('now edited', $this->read('blog/beta/index.html'));
    }

    public function testTheOriginPointsOnlyTheDynamicFormsAtThePhpOrigin(): void
    {
        $this->exporter('https://origin.example.com/')->build(new LocalDestination($this->out));
        $post = $this->read('blog/alpha/index.html');
        self::assertStringContainsString('action="https://origin.example.com/members/join"', $post);
        self::assertStringNotContainsString('action="/members/join"', $post);
        self::assertStringContainsString('action="https://origin.example.com/search"', $this->read('search/index.html'));
        self::assertStringContainsString('action="https://origin.example.com/docs/search"', $this->read('docs/search/index.html'));
        // Undo the one substitution and the file is the dynamic render again.
        $dynamic = (new TestClient($this->fx->app()))->get('/blog/alpha')->body;
        self::assertSame($dynamic, str_replace('https://origin.example.com/members/join', '/members/join', $post));
        // Feeds and the sitemap are never touched.
        self::assertSame((new TestClient($this->fx->app()))->get('/sitemap.xml')->body, $this->read('sitemap.xml'));
    }

    public function testABadOriginIsRefused(): void
    {
        foreach (['ftp://x.test', 'origin.example.com', 'https://x.test/path', 'https://x test'] as $bad) {
            $refused = false;
            try {
                $this->exporter($bad);
            } catch (BuildException) {
                $refused = true;
            }
            self::assertTrue($refused, "accepted $bad");
        }
    }

    public function testAssetsShipWithTheRightHeadersAndTheStaticFileWinsACollision(): void
    {
        $pub = $this->fx->root . '/public';
        mkdir($pub . '/media/2026/10', 0775, true);
        file_put_contents($pub . '/app.3f9a1c2b.css', 'body{}');
        file_put_contents($pub . '/logo.png', 'png-bytes');
        file_put_contents($pub . '/media/2026/10/pic.webp', 'webp');
        file_put_contents($pub . '/index.php', '<?php echo 1;');
        file_put_contents($pub . '/.htaccess', 'deny');
        file_put_contents($pub . '/robots.txt', "User-agent: *\nDisallow: /private\n");
        $report = $this->exporter(assets: $pub)->build(new LocalDestination($this->out));
        self::assertSame('body{}', $this->read('app.3f9a1c2b.css'));
        self::assertFileExists($this->out . '/media/2026/10/pic.webp');
        self::assertFileDoesNotExist($this->out . '/index.php');
        self::assertFileDoesNotExist($this->out . '/.htaccess');
        self::assertStringContainsString('Disallow: /private', $this->read('robots.txt'));
        self::assertNotEmpty(array_filter($report->warnings, static fn(string $w): bool => str_starts_with($w, 'robots.txt')));
        $headers = $this->read('_headers');
        self::assertStringContainsString("/app.3f9a1c2b.css\n  Cache-Control: public, max-age=31536000, immutable\n", $headers);
        self::assertStringNotContainsString('logo.png', $headers);
        self::assertStringContainsString('X-Content-Type-Options: nosniff', $headers);
    }

    public function testContentTypeAndCacheControlMapping(): void
    {
        self::assertSame('text/html; charset=utf-8', Delivery::contentType('blog/a/index.html'));
        self::assertSame('application/xml; charset=utf-8', Delivery::contentType('sitemap.xml'));
        self::assertSame('application/json; charset=utf-8', Delivery::contentType('search-index.json'));
        self::assertSame('image/webp', Delivery::contentType('media/x.WEBP'));
        self::assertSame('font/woff2', Delivery::contentType('f.woff2'));
        self::assertSame('application/octet-stream', Delivery::contentType('blob.xyz'));
        self::assertSame(Delivery::SHORT, Delivery::cacheControl('index.html'));
        self::assertSame(Delivery::SHORT, Delivery::cacheControl('rss.xml'));
        self::assertSame(Delivery::SHORT, Delivery::cacheControl('404.html'));
        self::assertSame(Delivery::IMMUTABLE, Delivery::cacheControl('assets/app-3f9a1c2b4d.js'));
        self::assertSame(Delivery::IMMUTABLE, Delivery::cacheControl('app.3f9a1c2b.css'));
        self::assertSame(Delivery::ASSET, Delivery::cacheControl('logo.png'));
        self::assertSame(Delivery::ASSET, Delivery::cacheControl('media/2026/photo.jpg'));
        self::assertFalse(Delivery::isHashed('style.min.css'));
        self::assertFalse(Delivery::isHashed('cafe.css'));
    }

    public function testSearchIndexListsPublishedIndexableContentOnly(): void
    {
        $this->exporter()->build(new LocalDestination($this->out));
        $index = json_decode($this->read('search-index.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $index['v']);
        $urls = array_column($index['docs'], 'u');
        self::assertContains('/blog/alpha', $urls);
        self::assertContains('/about', $urls);
        self::assertContains('/docs/guide/config', $urls);
        self::assertNotContains('/blog/secret-draft', $urls);
        self::assertNotContains('/hidden', $urls);
        $alpha = $index['docs'][array_search('/blog/alpha', $urls, true)];
        self::assertSame('Alpha', $alpha['t']);
        self::assertStringContainsString('zebra', $alpha['x']);
        self::assertStringNotContainsString('<', $alpha['x']);
    }

    public function testUnservedRoutesAreSkippedWithAWarningNotAnError(): void
    {
        $this->fx->write('settings.json', json_encode(['name' => 'No Base'], JSON_THROW_ON_ERROR));
        $report = $this->exporter()->build(new LocalDestination($this->out));
        self::assertFileDoesNotExist($this->out . '/sitemap.xml');
        self::assertFileDoesNotExist($this->out . '/rss.xml');
        self::assertFileExists($this->out . '/robots.txt');
        self::assertNotEmpty(array_filter($report->warnings, static fn(string $w): bool => str_starts_with($w, '/sitemap.xml')));
    }

    public function testAServerErrorFailsTheBuild(): void
    {
        $exporter = $this->exporter(render: static fn(string $p, array $q): array => ['status' => 500, 'body' => 'boom']);
        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('answered 500');
        $exporter->build(new LocalDestination($this->out));
    }

    public function testTheS3DestinationHeadsFirstAndOnlyPutsWhatChanged(): void
    {
        $exporter = $this->exporter();
        $files = $exporter->render($exporter->enumerate());
        $home = null;
        foreach ($files as $f) {
            if ($f->target === 'index.html') {
                $home = $f;
            }
        }
        self::assertNotNull($home);
        $t = new RecordingTransport([
            ['status' => 200, 'headers' => ['etag' => '"' . md5($home->bytes()) . '"', 'content-type' => $home->contentType, 'cache-control' => $home->cacheControl]],
            ['status' => 404, 'headers' => []],
            ['status' => 200, 'headers' => []],
            ['status' => 200, 'headers' => ['etag' => '"stale"', 'content-type' => $home->contentType, 'cache-control' => $home->cacheControl]],
            ['status' => 200, 'headers' => []],
        ]);
        $dest = new S3Destination(new S3('https://acct.r2.cloudflarestorage.com', 'site', 'auto', 'k', 's', $t));
        self::assertFalse($dest->put($home), 'identical object is skipped');
        self::assertCount(1, $t->calls);
        self::assertTrue($dest->put($home), 'a missing object is uploaded');
        self::assertSame(['HEAD', 'HEAD', 'PUT'], array_column($t->calls, 'method'));
        self::assertSame('https://acct.r2.cloudflarestorage.com/site/index.html', $t->calls[2]['url']);
        self::assertSame($home->contentType, $t->calls[2]['headers']['content-type']);
        self::assertSame($home->cacheControl, $t->calls[2]['headers']['cache-control']);
        self::assertTrue($dest->put($home), 'a stale ETag is uploaded');
        self::assertSame(['HEAD', 'HEAD', 'PUT', 'HEAD', 'PUT'], array_column($t->calls, 'method'));
    }

    public function testAThousandPagesBuildInBoundedTime(): void
    {
        for ($i = 1; $i <= 1000; $i++) {
            $day = sprintf('2026-%02d-%02d', intdiv($i - 1, 28) % 12 + 1, ($i - 1) % 28 + 1);
            $this->fx->write("posts/$day-bulk-$i.md", $this->fx->post("Bulk Post $i", $day . 'T09:00:00Z', 'tags: [t' . ($i % 7) . "]\n", "Body of bulk post $i with some words to index.\n"));
        }
        $this->fx->reindex();
        $start = microtime(true);
        $report = $this->exporter()->build(new LocalDestination($this->out));
        $took = microtime(true) - $start;
        self::assertFileExists($this->out . '/blog/bulk-post-1000/index.html');
        self::assertFileExists($this->out . '/blog/page/100/index.html');
        self::assertGreaterThan(1000, $report->total());
        self::assertLessThan(20.0, $took, sprintf('1,000 pages took %.1fs', $took));
        $again = microtime(true);
        $second = $this->exporter()->build(new LocalDestination($this->out));
        self::assertSame([], $second->written);
        self::assertLessThan(20.0, microtime(true) - $again);
    }

    /** @return array{0: int, 1: string} */
    private function kip(string $args, string $phpFlags = ''): array
    {
        $env = 'KIP_DATA_DIR=' . escapeshellarg($this->fx->data) . ' KIP_CONTENT_DIR=' . escapeshellarg($this->fx->content)
            . ' KIP_S3_ACCESS_KEY_ID= KIP_S3_SECRET_ACCESS_KEY= AWS_ACCESS_KEY_ID= AWS_SECRET_ACCESS_KEY= KIP_ORIGIN=';
        exec($env . ' ' . escapeshellarg(PHP_BINARY) . ' ' . $phpFlags . ' ' . escapeshellarg(dirname(__DIR__) . '/demo/bin/kip') . ' ' . $args . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testTheCliBuildsToADirectoryAndASecondRunWritesNothing(): void
    {
        [$code, $out] = $this->kip('cms:build --out=' . escapeshellarg($this->out));
        self::assertSame(0, $code, $out);
        self::assertMatchesRegularExpression('/^Built \d+ files into .*: \d+ written, 0 unchanged\.$/m', $out);
        self::assertSame((new TestClient($this->fx->app()))->get('/blog/alpha')->body, $this->read('blog/alpha/index.html'));
        [$code, $out] = $this->kip('cms:build --out=' . escapeshellarg($this->out));
        self::assertSame(0, $code, $out);
        self::assertMatchesRegularExpression('/: 0 written, \d+ unchanged\.$/m', $out);
    }

    /** @return array<string, string> every file under $dir, keyed by its path, valued by its bytes */
    private function snapshot(string $dir): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $files[substr($f->getPathname(), strlen($dir) + 1)] = (string) file_get_contents($f->getPathname());
        }
        ksort($files);
        return $files;
    }

    public function testWorkerProcessesWriteExactlyTheBytesOneProcessWrites(): void
    {
        $one = $this->fx->root . '/one';
        $many = $this->fx->root . '/many';
        [$code, $out] = $this->kip('cms:build --jobs=1 --out=' . escapeshellarg($one));
        self::assertSame(0, $code, $out);
        [$code, $out] = $this->kip('cms:build --jobs=3 --out=' . escapeshellarg($many));
        self::assertSame(0, $code, $out);
        $expected = $this->snapshot($one);
        self::assertGreaterThan(5, count($expected));
        self::assertSame($expected, $this->snapshot($many));
    }

    public function testWorkerProcessesCarryTheOriginAndTheOtherRenderFlagsThrough(): void
    {
        $one = $this->fx->root . '/one';
        $many = $this->fx->root . '/many';
        $flags = ' --origin=https://origin.example.com --alias-pages --client-search';
        [$code, $out] = $this->kip('cms:build' . $flags . ' --out=' . escapeshellarg($one));
        self::assertSame(0, $code, $out);
        [$code, $out] = $this->kip('cms:build --jobs=2' . $flags . ' --out=' . escapeshellarg($many));
        self::assertSame(0, $code, $out);
        self::assertSame($this->snapshot($one), $this->snapshot($many));
        self::assertStringContainsString('https://origin.example.com/members/join', (string) file_get_contents($many . '/blog/alpha/index.html'));
    }

    public function testWorkerWarningsComeBackInPageOrder(): void
    {
        $this->fx->write('settings.json', json_encode(['name' => 'No Base'], JSON_THROW_ON_ERROR));
        $this->fx->reindex();
        $one = $this->fx->root . '/one';
        $many = $this->fx->root . '/many';
        [, $outOne] = $this->kip('cms:build --out=' . escapeshellarg($one));
        [, $outMany] = $this->kip('cms:build --jobs=4 --out=' . escapeshellarg($many));
        self::assertStringContainsString('Note: ', $outOne, 'the fixture must produce at least one warning for this test to mean anything');
        self::assertSame($outOne, str_replace($many, $one, $outMany));
    }

    public function testJobsWithoutProcOpenFallsBackToOneProcessWithANote(): void
    {
        $one = $this->fx->root . '/one';
        $many = $this->fx->root . '/many';
        [$code, $out] = $this->kip('cms:build --out=' . escapeshellarg($one));
        self::assertSame(0, $code, $out);
        [$code, $out] = $this->kip('cms:build --jobs=3 --out=' . escapeshellarg($many), '-d disable_functions=proc_open');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Note: --jobs needs proc_open', $out);
        self::assertSame($this->snapshot($one), $this->snapshot($many));
    }

    public function testJobsWithPruneDeletesTheSameFilesAsOneProcessAndDryRunDeletesNothing(): void
    {
        $one = $this->fx->root . '/one';
        $many = $this->fx->root . '/many';
        foreach ([$one, $many] as $dir) {
            [$code, $out] = $this->kip('cms:build --out=' . escapeshellarg($dir));
            self::assertSame(0, $code, $out);
            file_put_contents($dir . '/stale.html', 'old');
        }
        [$code, $out] = $this->kip('cms:build --jobs=3 --dry-run --prune --out=' . escapeshellarg($many));
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('stale.html', $out);
        self::assertFileExists($many . '/stale.html', 'a dry run deletes nothing');
        [$code, $out] = $this->kip('cms:build --prune --out=' . escapeshellarg($one));
        self::assertSame(0, $code, $out);
        [$code, $out] = $this->kip('cms:build --jobs=3 --prune --out=' . escapeshellarg($many));
        self::assertSame(0, $code, $out);
        self::assertFileDoesNotExist($many . '/stale.html');
        self::assertSame($this->snapshot($one), $this->snapshot($many));
    }

    public function testAWorkerThatSawDifferentContentFailsTheBuild(): void
    {
        $exporter = $this->exporter();
        $code = '$o = array_pop($argv); file_put_contents(substr($o, strlen("--worker-out=")), serialize(["files" => [], "warnings" => [], "digest" => "not-this-build"]));';
        $exporter->useWorkers(new \Kip\Cms\Export\Workers([PHP_BINARY, '-r', $code, '--'], 2));
        $this->expectException(\Kip\Cms\Export\BuildException::class);
        $this->expectExceptionMessage('KIP_E_BUILD_WORKERS: a worker saw different content');
        $exporter->render($exporter->enumerate());
    }

    public function testTheCliRejectsBadJobsAndWorkerFlags(): void
    {
        foreach (['--jobs=0', '--jobs=-2', '--jobs=many', '--jobs=', '--worker=0/2', '--worker-out=x', '--worker=2/2 --worker-out=x --jobs=2', '--worker=bad --worker-out=x'] as $args) {
            [$code, $out] = $this->kip('cms:build --out=' . escapeshellarg($this->out) . ' ' . $args);
            self::assertSame(2, $code, $args);
            self::assertStringContainsString('Usage: php bin/kip cms:build', $out);
        }
    }

    public function testTheCliPassesTheOriginThrough(): void
    {
        [$code, $out] = $this->kip('cms:build --out=' . escapeshellarg($this->out) . ' --origin=https://origin.example.com');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('action="https://origin.example.com/members/join"', $this->read('blog/alpha/index.html'));
        [$code, $out] = $this->kip('cms:build --out=' . escapeshellarg($this->out) . ' --origin=nonsense');
        self::assertSame(1, $code);
        self::assertStringContainsString('KIP_E_BUILD_ORIGIN', $out);
    }

    public function testTheCliS3PathNeedsCredentialsFromTheEnvironmentAndNeverTouchesTheNetworkWithoutThem(): void
    {
        [$code, $out] = $this->kip('cms:build --s3-bucket=site --s3-endpoint=https://acct.r2.cloudflarestorage.com');
        self::assertSame(2, $code);
        self::assertStringContainsString('KIP_S3_ACCESS_KEY_ID', $out);
    }

    public function testTheCliRejectsUnusableFlagCombinations(): void
    {
        foreach (['--s3-bucket=site', '--s3-endpoint=https://x.test', '--s3-region=eu', '--bogus', '--out=x --s3-bucket=b --s3-endpoint=https://x.test'] as $args) {
            [$code, $out] = $this->kip('cms:build ' . $args);
            self::assertSame(2, $code, $args);
            self::assertStringContainsString('Usage: php bin/kip cms:build', $out);
        }
    }

    public function testOnlyAuthorsWithPublishedPostsGetAPage(): void
    {
        $this->exporter()->build(new LocalDestination($this->out));
        self::assertFileExists($this->out . '/author/danilo/index.html');
        self::assertFileDoesNotExist($this->out . '/author/quiet/index.html');
        $targets = array_map(static fn(Page $p): string => $p->urlPath, $this->exporter()->enumerate());
        self::assertNotContains('/author/quiet', $targets);
    }

    public function testAnAuthorWithNoPublishedPostsIs404LiveAndAbsentFromTheExport(): void
    {
        $live = (new TestClient($this->fx->app()))->get('/author/quiet');
        self::assertSame(404, $live->status);
        $targets = array_map(static fn(Page $p): string => $p->urlPath, $this->exporter()->enumerate());
        self::assertNotContains('/author/quiet', $targets);
        self::assertContains('/author/danilo', $targets);
    }

    public function testSearchIndexDropsAnIndexRowWhoseUrlIsNotAPlainSitePath(): void
    {
        $db = $this->fx->pdo();
        $db->exec("INSERT INTO content_index (path, type, status, slug, title, meta, file_hash, file_mtime, indexed_at)
                   VALUES ('pages/evil.md', 'page', 'published', '//evil.com', 'Evil', '{}', 'h', 1, '2026-01-01')");
        $db->exec("INSERT INTO content_html (path, html) VALUES ('pages/evil.md', '<p>x</p>')");
        $files = $this->exporter()->render([]);
        $index = '';
        foreach ($files as $f) {
            if ($f->target === 'search-index.json') {
                $index = $f->bytes();
            }
        }
        self::assertStringNotContainsString('evil.com', $index);
        self::assertStringContainsString('"u":"/about"', $index, 'good pages stay');
    }
}
