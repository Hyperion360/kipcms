<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Document;
use Kip\Cms\FrontmatterException;
use PHPUnit\Framework\TestCase;

final class DocumentTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kipcms-doc-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        @rmdir($this->dir);
    }

    public function testSplitsFrontmatterAndBody(): void
    {
        $d = Document::fromString("---\ntitle: Hello\ntags: [a, b]\n---\n# Body\n\ntext\n", 'posts/x.md');
        $this->assertSame(['title' => 'Hello', 'tags' => ['a', 'b']], $d->meta);
        $this->assertSame("# Body\n\ntext\n", $d->body);
        $this->assertSame('posts/x.md', $d->path);
    }

    public function testNoFrontmatterMeansWholeFileIsBody(): void
    {
        $d = Document::fromString("# Just markdown\n");
        $this->assertSame([], $d->meta);
        $this->assertSame("# Just markdown\n", $d->body);
    }

    public function testEmptyFrontmatterBlock(): void
    {
        $d = Document::fromString("---\n---\nbody");
        $this->assertSame([], $d->meta);
        $this->assertSame('body', $d->body);
    }

    public function testCrlfAndBomAreTolerated(): void
    {
        $d = Document::fromString("\xEF\xBB\xBF---\r\ntitle: Hi\r\n---\r\nbody\r\n");
        $this->assertSame('Hi', $d->meta['title']);
        $this->assertSame("body\n", $d->body);
    }

    public function testUnclosedFrontmatterThrowsWithFileAndLine(): void
    {
        try {
            Document::fromString("---\ntitle: x\n", 'posts/bad.md');
            $this->fail('expected exception');
        } catch (FrontmatterException $e) {
            $this->assertStringContainsString('posts/bad.md:1', $e->getMessage());
        }
    }

    public function testParseErrorsReportFileLinesRelativeToTheWholeFile(): void
    {
        try {
            Document::fromString("---\ntitle: ok\nbroken line\n---\nbody", 'posts/bad.md');
            $this->fail('expected exception');
        } catch (FrontmatterException $e) {
            $this->assertSame(3, $e->lineNo);
        }
    }

    public function testSaveThenLoadRoundTrip(): void
    {
        $file = $this->dir . '/sub/dir/post.md';
        $doc = new Document(
            ['title' => 'A: "quoted" title', 'tags' => ['x', 'y'], 'docs' => ['section' => 'guide', 'order' => 2], 'sources' => [['url' => 'https://e.com', 'title' => 'T']]],
            "# Heading\n\nBody with --- inside\n---\nmore\n",
        );
        $hash = $doc->save($file);
        $loaded = Document::load($file);
        $this->assertSame($doc->meta, $loaded->meta);
        $this->assertSame($doc->body, $loaded->body);
        $this->assertSame($hash, $loaded->hash());
        $this->assertSame(hash('sha256', (string) file_get_contents($file)), $hash);
    }

    public function testHashIsOfTheFileBytesAsLoaded(): void
    {
        $raw = "---\ntitle:   Spaced   \n# a comment\n---\nbody\n";
        $d = Document::fromString($raw);
        $this->assertSame(hash('sha256', $raw), $d->hash());
        $this->assertNotSame($d->hash(), $d->withBody('changed')->hash());
    }

    public function testSaveLeavesNoTempFilesBehind(): void
    {
        (new Document(['title' => 'x'], 'b'))->save($this->dir . '/a.md');
        $names = array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']));
        sort($names);
        $this->assertSame(['.kip-write.lock', 'a.md'], $names);
    }

    public function testSlugDerivation(): void
    {
        $this->assertSame('announcing-kipcms', Document::slugify('Announcing KipCMS!'));
        $this->assertSame('a-b-c', Document::slugify('  A -- b__c  '));
        $this->assertSame('', Document::slugify('!!!'));
        $this->assertSame('explicit', (new Document(['title' => 'T', 'slug' => 'explicit'], ''))->slug());
        $this->assertSame('from-title', (new Document(['title' => 'From Title'], ''))->slug());
        $this->assertSame('', (new Document([], ''))->slug());
    }

    public function testLineOfRecoversFrontmatterLines(): void
    {
        $d = Document::fromString("---\ntitle: T\nslug: s\ndocs:\n  section: guide\n  order: 1\n---\nbody");
        $this->assertSame(2, $d->lineOf('title'));
        $this->assertSame(3, $d->lineOf('slug'));
        $this->assertSame(4, $d->lineOf('docs'));
        $this->assertSame(6, $d->lineOf('docs.order'));
        $this->assertNull($d->lineOf('missing'));
    }

    public function testConcurrentSavesKeepOneWholeFile(): void
    {
        $file = $this->dir . '/race.md';
        $variants = ['a', 'b', 'c', 'd'];
        $procs = [];
        foreach ($variants as $v) {
            $cmd = [PHP_BINARY, __DIR__ . '/fixtures/save_worker.php', dirname(__DIR__) . '/vendor/autoload.php', $file, $v, '30'];
            $procs[$v] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($procs[$v]);
        }
        $samples = 0;
        $deadline = microtime(true) + 20;
        $running = true;
        while ($running && microtime(true) < $deadline) {
            if (is_file($file)) {
                $samples++;
                $this->assertWholeVariant((string) file_get_contents($file), $variants);
            }
            $running = false;
            foreach ($procs as $p) {
                $running = $running || (proc_get_status($p)['running']);
            }
        }
        foreach ($procs as $p) {
            $this->assertSame(0, proc_close($p));
        }
        $this->assertGreaterThan(0, $samples);
        $this->assertWholeVariant((string) file_get_contents($file), $variants);
        $this->assertSame([], glob($this->dir . '/.race.md.tmp.*') ?: []);
    }

    /** @param list<string> $variants */
    private function assertWholeVariant(string $content, array $variants): void
    {
        $ok = false;
        foreach ($variants as $v) {
            $expected = (new Document(['title' => "Variant $v", 'slug' => 'v-' . $v], str_repeat("variant $v line\n", 4000)))->render();
            if ($content === $expected) {
                $ok = true;
            }
        }
        $this->assertTrue($ok, 'file content is not exactly one writer\'s output (interleaved or truncated)');
    }
}
