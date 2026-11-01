<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Document;
use Kip\Cms\Tests\Support\AdminHelpers;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Cms\Tests\Support\Images;
use Kip\Cms\Validator;
use Kip\Http\Response;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class MediaTest extends TestCase
{
    use AdminHelpers;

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

    /** Writes bytes to a temp file and returns a $_FILES entry for it. @return array<string, mixed> */
    private function upload(string $name, string $bytes): array
    {
        $tmp = $this->fx->root . '/' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $bytes);
        return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
    }

    private function send(TestClient $http, string $name, string $bytes, string $alt): Response
    {
        return $http->request('POST', '/admin/cms/media/upload', [], ['_token' => $http->csrfToken(), 'alt' => $alt], [], ['file' => $this->upload($name, $bytes)]);
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return $this->fx->pdo()->query('SELECT * FROM media_index ORDER BY path')->fetchAll();
    }

    /** @return list<string> */
    private function filesOnDisk(): array
    {
        if (!is_dir($this->fx->media)) {
            return [];
        }
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->fx->media, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $out[] = (string) $f;
        }
        return $out;
    }

    public function testUploadStoresTheFileIndexesItAndReadsDimensions(): void
    {
        $http = $this->admin($this->fx);
        $r = $this->send($http, 'Banner Photo.JPG', Images::jpeg(), 'A grey banner');
        self::assertSame(302, $r->status);
        $rows = $this->rows();
        self::assertCount(1, $rows);
        self::assertMatchesRegularExpression('~^media/\d{4}/\d{2}/[0-9a-f]{16}\.jpg$~', $rows[0]['path']);
        self::assertSame('image/jpeg', $rows[0]['mime']);
        self::assertSame(3, (int) $rows[0]['width']);
        self::assertSame(2, (int) $rows[0]['height']);
        self::assertSame(strlen(Images::jpeg()), (int) $rows[0]['bytes']);
        self::assertSame('A grey banner', $rows[0]['alt']);
        self::assertSame('boss@example.test', $rows[0]['uploaded_by']);
        self::assertFileExists($this->fx->media . '/' . substr($rows[0]['path'], strlen('media/')));
    }

    public function testAltTextIsRequiredAndNothingIsKeptWithout(): void
    {
        $http = $this->admin($this->fx);
        foreach (['', '   '] as $alt) {
            $r = $this->send($http, 'a.png', Images::png(), $alt);
            self::assertSame(422, $r->status);
            self::assertStringContainsString('alt text', strtolower($r->body));
        }
        self::assertSame([], $this->rows());
        self::assertSame([], $this->filesOnDisk());
    }

    public function testAJpgThatIsNotAJpegIsRejectedByItsMagicBytes(): void
    {
        $r = $this->send($this->admin($this->fx), 'photo.jpg', "<?php echo 'pwned';\n", 'Looks like a photo');
        self::assertSame(422, $r->status);
        self::assertSame([], $this->rows());
        self::assertSame([], $this->filesOnDisk());
    }

    public function testAPngRenamedToJpgIsRejected(): void
    {
        $r = $this->send($this->admin($this->fx), 'photo.jpg', Images::png(), 'Wrong extension');
        self::assertSame(422, $r->status);
        self::assertSame([], $this->rows());
    }

    public function testSvgAndHtmlAreNeverAccepted(): void
    {
        $http = $this->admin($this->fx);
        foreach (['logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'page.html' => '<script>alert(1)</script>', 'x.php' => '<?php', 'x.phtml' => '<?php'] as $name => $bytes) {
            self::assertSame(422, $this->send($http, $name, $bytes, 'Some alt')->status, $name);
        }
        self::assertSame([], $this->rows());
        self::assertSame([], $this->filesOnDisk());
    }

    public function testNoFileIs422(): void
    {
        $http = $this->admin($this->fx);
        $r = $http->post('/admin/cms/media/upload', ['_token' => $http->csrfToken(), 'alt' => 'x']);
        self::assertSame(422, $r->status);
    }

    public function testListingShowsEachFileWithItsAlt(): void
    {
        $http = $this->admin($this->fx);
        $this->send($http, 'a.png', Images::png(), 'First <b>image</b>');
        $r = $http->get('/admin/cms/media');
        self::assertSame(200, $r->status);
        self::assertStringContainsString('First &lt;b&gt;image&lt;/b&gt;', $r->body);
        self::assertStringNotContainsString('<b>image', $r->body);
        self::assertStringContainsString($this->rows()[0]['path'], $r->body);
        self::assertStringContainsString('1 x 1', $r->body);
    }

    public function testAltCanBeEditedButNotBlanked(): void
    {
        $http = $this->admin($this->fx);
        $this->send($http, 'a.png', Images::png(), 'Old alt');
        $path = $this->rows()[0]['path'];
        $r = $http->post('/admin/cms/media/alt', ['_token' => $http->csrfToken(), 'path' => $path, 'alt' => 'New alt']);
        self::assertSame(302, $r->status);
        self::assertSame('New alt', $this->rows()[0]['alt']);
        $r = $http->post('/admin/cms/media/alt', ['_token' => $http->csrfToken(), 'path' => $path, 'alt' => ' ']);
        self::assertSame(422, $r->status);
        self::assertSame('New alt', $this->rows()[0]['alt']);
        $r = $http->post('/admin/cms/media/alt', ['_token' => $http->csrfToken(), 'path' => 'media/2026/01/none.png', 'alt' => 'x']);
        self::assertSame(404, $r->status);
    }

    public function testAnonymousAndTokenlessRequestsAreRefused(): void
    {
        $anon = new TestClient($this->fx->app());
        self::assertSame(404, $anon->get('/admin/cms/media')->status);
        self::assertSame(404, $anon->request('POST', '/admin/cms/media/upload', [], ['alt' => 'x'], [], ['file' => $this->upload('a.png', Images::png())])->status);
        $http = $this->admin($this->fx);
        $r = $http->request('POST', '/admin/cms/media/upload', [], ['alt' => 'x'], [], ['file' => $this->upload('a.png', Images::png())]);
        self::assertSame(403, $r->status);
        self::assertSame([], $this->rows());
    }

    public function testOgImageMustExistInTheMediaIndexToPublish(): void
    {
        $http = $this->admin($this->fx);
        $this->send($http, 'a.png', Images::png(), 'Cover');
        $path = $this->rows()[0]['path'];
        $validator = new Validator($this->fx->pdo());
        $doc = static fn(string $og): Document => Document::fromString("---\ntitle: T\nstatus: published\npublished_at: 2026-10-27T09:00:00Z\nauthor: danilo\nsummary: S\nog_image: $og\n---\nBody\n", 'posts/t.md');
        $codes = static fn(array $vs): array => array_map(static fn($v) => $v->code, $vs);
        self::assertNotContains('KIP_E_OG_IMAGE_MISSING', $codes($validator->forPublish($doc($path))));
        self::assertContains('KIP_E_OG_IMAGE_MISSING', $codes($validator->forPublish($doc('media/2026/10/missing.jpg'))));
    }

    public function testTheMediaIndexSurvivesAFullReindex(): void
    {
        $http = $this->admin($this->fx);
        $this->send($http, 'a.png', Images::png(), 'Cover');
        $this->fx->reindex();
        self::assertCount(1, $this->rows());
    }
}
