<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\S3;
use Kip\Cms\S3Exception;
use Kip\Cms\Tests\Support\RecordingTransport;
use PHPUnit\Framework\TestCase;

final class S3Test extends TestCase
{
    // Published fixture credentials from the AWS Signature Version 4 documentation for S3.
    // Split in two so secret scanners do not flag the well-known documentation key.
    private const KEY = 'AKIA' . 'IOSFODNN7EXAMPLE';
    private const SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';
    private const DATE = '20130524T000000Z';
    private const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public function testAuthorizationMatchesTheAwsGetObjectExample(): void
    {
        $auth = S3::authorization('GET', '/test.txt', [], [
            'host' => 'examplebucket.s3.amazonaws.com',
            'range' => 'bytes=0-9',
            'x-amz-content-sha256' => self::EMPTY_HASH,
            'x-amz-date' => self::DATE,
        ], self::EMPTY_HASH, self::KEY, self::SECRET, 'us-east-1', self::DATE);
        self::assertSame(
            'AWS4-HMAC-SHA256 Credential=' . self::KEY . '/20130524/us-east-1/s3/aws4_request, '
            . 'SignedHeaders=host;range;x-amz-content-sha256;x-amz-date, '
            . 'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
            $auth
        );
    }

    public function testAuthorizationMatchesTheAwsPutObjectExample(): void
    {
        $body = 'Welcome to Amazon S3.';
        $hash = hash('sha256', $body);
        self::assertSame('44ce7dd67c959e0d3524ffac1771dfbba87d2b6b4b4e99e42034a8b803f8b072', $hash);
        $auth = S3::authorization('PUT', S3::canonicalUri('test$file.text'), [], [
            'date' => 'Fri, 24 May 2013 00:00:00 GMT',
            'host' => 'examplebucket.s3.amazonaws.com',
            'x-amz-content-sha256' => $hash,
            'x-amz-date' => self::DATE,
            'x-amz-storage-class' => 'REDUCED_REDUNDANCY',
        ], $hash, self::KEY, self::SECRET, 'us-east-1', self::DATE);
        self::assertStringContainsString('SignedHeaders=date;host;x-amz-content-sha256;x-amz-date;x-amz-storage-class', $auth);
        self::assertStringEndsWith('Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd', $auth);
    }

    public function testAuthorizationMatchesTheAwsListObjectsExample(): void
    {
        $auth = S3::authorization('GET', '/', ['max-keys' => '2', 'prefix' => 'J'], [
            'host' => 'examplebucket.s3.amazonaws.com',
            'x-amz-content-sha256' => self::EMPTY_HASH,
            'x-amz-date' => self::DATE,
        ], self::EMPTY_HASH, self::KEY, self::SECRET, 'us-east-1', self::DATE);
        self::assertStringEndsWith('Signature=34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', $auth);
    }

    public function testCanonicalUriEncodesEachSegmentAndKeepsSlashes(): void
    {
        self::assertSame('/a/b%20c/d%24e.html', S3::canonicalUri('a/b c/d$e.html'));
        self::assertSame('/', S3::canonicalUri(''));
    }

    public function testVirtualHostPutSignsTheHostBucketAndBody(): void
    {
        $t = new RecordingTransport([['status' => 200, 'headers' => []]]);
        $s3 = new S3('https://s3.amazonaws.com', 'examplebucket', 'us-east-1', self::KEY, self::SECRET, $t, pathStyle: false, clock: fn(): int => 1369353600);
        $s3->put('test$file.text', 'Welcome to Amazon S3.', 'text/plain', 'public, max-age=60');
        $c = $t->calls[0];
        self::assertSame('PUT', $c['method']);
        self::assertSame('https://examplebucket.s3.amazonaws.com/test%24file.text', $c['url']);
        self::assertSame('Welcome to Amazon S3.', $c['body']);
        self::assertSame('text/plain', $c['headers']['content-type']);
        self::assertSame('public, max-age=60', $c['headers']['cache-control']);
        self::assertSame(self::DATE, $c['headers']['x-amz-date']);
        self::assertArrayNotHasKey('host', $c['headers']);
        self::assertStringContainsString('SignedHeaders=cache-control;content-type;host;x-amz-content-sha256;x-amz-date,', $c['headers']['authorization']);
        // The signature covers exactly what was sent: recompute it from the recorded request.
        $again = S3::authorization('PUT', '/test%24file.text', [], [
            'cache-control' => 'public, max-age=60', 'content-type' => 'text/plain', 'host' => 'examplebucket.s3.amazonaws.com',
            'x-amz-content-sha256' => hash('sha256', 'Welcome to Amazon S3.'), 'x-amz-date' => self::DATE,
        ], hash('sha256', 'Welcome to Amazon S3.'), self::KEY, self::SECRET, 'us-east-1', self::DATE);
        self::assertSame($again, $c['headers']['authorization']);
    }

    public function testPathStyleKeepsThePortAndPrefixesBucketAndKeyPrefix(): void
    {
        $t = new RecordingTransport([['status' => 200, 'headers' => []]]);
        $s3 = new S3('http://127.0.0.1:9000', 'site', 'auto', 'k', 's', $t, prefix: '/live/', clock: fn(): int => 1369353600);
        $s3->put('/blog/x/index.html', '<p>x</p>', 'text/html; charset=utf-8', '');
        self::assertSame('http://127.0.0.1:9000/site/live/blog/x/index.html', $t->calls[0]['url']);
        self::assertArrayNotHasKey('cache-control', $t->calls[0]['headers']);
    }

    public function testHeadReturnsMetadataOrNullAndOtherAnswersThrow(): void
    {
        $t = new RecordingTransport([
            ['status' => 200, 'headers' => ['etag' => '"abc123"', 'content-type' => 'text/html', 'cache-control' => 'public, max-age=60']],
            ['status' => 404, 'headers' => []],
            ['status' => 403, 'headers' => []],
        ]);
        $s3 = new S3('https://example.r2.cloudflarestorage.com', 'b', 'auto', 'k', 's', $t);
        self::assertSame(['etag' => 'abc123', 'content_type' => 'text/html', 'cache_control' => 'public, max-age=60'], $s3->head('a.html'));
        self::assertNull($s3->head('missing.html'));
        $this->expectException(S3Exception::class);
        $s3->head('denied.html');
    }

    public function testPutThrowsOnAServerError(): void
    {
        $s3 = new S3('https://s3.example.com', 'b', 'auto', 'k', 's', new RecordingTransport([['status' => 500, 'headers' => []]]));
        $this->expectException(S3Exception::class);
        $this->expectExceptionMessage('HTTP 500');
        $s3->put('a.html', 'x', 'text/html', '');
    }

    public function testConfigIsValidatedUpFront(): void
    {
        $t = new RecordingTransport([]);
        foreach ([
            ['ftp://x.test', 'b', 'k', 's'],
            ['https://', 'b', 'k', 's'],
            ['http://remote.example.com', 'b', 'k', 's'],
            ['https://x.test', '', 'k', 's'],
            ['https://x.test', 'b', '', 's'],
            ['https://x.test', 'b', 'k', ''],
        ] as [$endpoint, $bucket, $key, $secret]) {
            $refused = false;
            try {
                new S3($endpoint, $bucket, 'auto', $key, $secret, $t);
            } catch (S3Exception) {
                $refused = true;
            }
            self::assertTrue($refused, "accepted $endpoint / $bucket");
        }
    }

    private static function listing(array $keys, ?string $next = null): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult><IsTruncated>' . ($next === null ? 'false' : 'true') . '</IsTruncated>';
        foreach ($keys as $k) {
            $xml .= '<Contents><Key>' . htmlspecialchars($k, ENT_XML1) . '</Key><Size>1</Size></Contents>';
        }
        return $xml . ($next === null ? '' : '<NextContinuationToken>' . $next . '</NextContinuationToken>') . '</ListBucketResult>';
    }

    public function testListKeysUsesListObjectsV2WithThePrefixAndFollowsPagination(): void
    {
        $t = new RecordingTransport([
            ['status' => 200, 'headers' => [], 'body' => self::listing(['site/a.html', 'site/b&c.html'], 'tok/1=')],
            ['status' => 200, 'headers' => [], 'body' => self::listing(['site/dir/c.html'])],
        ]);
        $s3 = new S3('https://s3.example.com', 'bkt', 'auto', 'k', 's', $t, true, 'site');
        self::assertSame(['a.html', 'b&c.html', 'dir/c.html'], $s3->listKeys());
        self::assertCount(2, $t->calls);
        self::assertSame('GET', $t->calls[0]['method']);
        self::assertSame('https://s3.example.com/bkt?list-type=2&prefix=site%2F', $t->calls[0]['url']);
        self::assertSame('https://s3.example.com/bkt?continuation-token=tok%2F1%3D&list-type=2&prefix=site%2F', $t->calls[1]['url']);
        self::assertStringContainsString('SignedHeaders=host;x-amz-content-sha256;x-amz-date', $t->calls[0]['headers']['authorization']);
    }

    public function testListKeysIgnoresKeysOutsideThePrefixAndAnErrorThrows(): void
    {
        $t = new RecordingTransport([
            ['status' => 200, 'headers' => [], 'body' => self::listing(['other/x.html', 'site/ok.html', 'site/../evil'])],
            ['status' => 403, 'headers' => [], 'body' => ''],
        ]);
        $s3 = new S3('https://s3.example.com', 'bkt', 'auto', 'k', 's', $t, true, 'site');
        self::assertSame(['ok.html'], $s3->listKeys());
        $this->expectException(S3Exception::class);
        $this->expectExceptionMessage('KIP_E_S3_LIST');
        $s3->listKeys();
    }

    public function testDeleteKeysPostsOneSignedDeleteObjectsRequestPerThousand(): void
    {
        $t = new RecordingTransport([]);
        $s3 = new S3('https://s3.example.com', 'bkt', 'auto', 'k', 's', $t, true, 'site');
        $keys = [];
        for ($i = 0; $i < 1001; $i++) {
            $keys[] = "old/$i&.html";
        }
        $s3->deleteKeys($keys);
        self::assertCount(2, $t->calls);
        self::assertSame('POST', $t->calls[0]['method']);
        self::assertSame('https://s3.example.com/bkt?delete=', $t->calls[0]['url']);
        self::assertSame(base64_encode(md5($t->calls[0]['body'], true)), $t->calls[0]['headers']['content-md5']);
        self::assertSame(1000, substr_count($t->calls[0]['body'], '<Object>'));
        self::assertStringContainsString('<Key>site/old/0&amp;.html</Key>', $t->calls[0]['body']);
        self::assertSame(1, substr_count($t->calls[1]['body'], '<Object>'));
    }

    public function testDeleteKeysRefusesUnsafeKeysAndReportsPerKeyErrors(): void
    {
        $t = new RecordingTransport([['status' => 200, 'headers' => [], 'body' => '<DeleteResult><Error><Key>site/x</Key><Code>AccessDenied</Code></Error></DeleteResult>']]);
        $s3 = new S3('https://s3.example.com', 'bkt', 'auto', 'k', 's', $t, true, 'site');
        foreach (['', '/abs', 'a/../b', '../x'] as $bad) {
            try {
                $s3->deleteKeys([$bad]);
                self::fail("accepted '$bad'");
            } catch (S3Exception $e) {
                self::assertStringContainsString('KIP_E_S3_DELETE', $e->getMessage());
            }
        }
        self::assertSame([], $t->calls);
        $this->expectException(S3Exception::class);
        $this->expectExceptionMessage('AccessDenied');
        $s3->deleteKeys(['x']);
    }
}
