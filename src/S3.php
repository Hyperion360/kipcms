<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * A small S3-compatible client: AWS Signature Version 4 with a hashed payload, zero dependencies.
 * Works against AWS S3, Cloudflare R2, Backblaze B2 and MinIO through a custom endpoint, in
 * path-style (endpoint/bucket/key, the default for custom endpoints) or virtual-host style
 * (bucket.endpoint/key, what AWS prefers). Only PutObject and HeadObject exist, which is all
 * a static export needs. The network sits behind an S3Transport, so tests never touch it.
 */
final class S3
{
    /** @var \Closure(): int */
    private readonly \Closure $clock;
    private readonly string $scheme;
    private readonly string $host;
    private readonly string $prefix;

    /**
     * @param string $endpoint scheme and host, such as https://s3.amazonaws.com or https://ACCOUNT.r2.cloudflarestorage.com:443
     * @param (\Closure(): int)|null $clock unix seconds; injectable for tests
     */
    public function __construct(
        string $endpoint,
        private readonly string $bucket,
        private readonly string $region,
        private readonly string $accessKey,
        private readonly string $secretKey,
        private readonly S3Transport $transport,
        private readonly bool $pathStyle = true,
        string $prefix = '',
        ?\Closure $clock = null,
    ) {
        foreach (['bucket' => $bucket, 'region' => $region, 'access key' => $accessKey, 'secret key' => $secretKey] as $what => $v) {
            if ($v === '') {
                throw new S3Exception("KIP_E_S3_CONFIG: the S3 $what is empty.");
            }
        }
        $parts = parse_url($endpoint) ?: [];
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        if ($host === '' || !in_array($scheme, ['https', 'http'], true)) {
            throw new S3Exception("KIP_E_S3_CONFIG: the S3 endpoint '$endpoint' needs a scheme and a host, such as https://s3.example.com.");
        }
        $loopback = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if ($scheme === 'http' && !$loopback) {
            throw new S3Exception('KIP_E_S3_CONFIG: the S3 endpoint must be https, except for a loopback host such as a local MinIO.');
        }
        $port = $parts['port'] ?? null;
        $this->scheme = $scheme;
        $this->host = $host . ($port !== null ? ':' . $port : '');
        $this->prefix = trim($prefix, '/');
        $this->clock = $clock ?? static fn(): int => time();
    }

    /** Stores one object. @throws S3Exception on any non-2xx answer */
    public function put(string $key, string $body, string $contentType, string $cacheControl): void
    {
        $extra = ['content-type' => $contentType];
        if ($cacheControl !== '') {
            $extra['cache-control'] = $cacheControl;
        }
        $r = $this->call('PUT', $key, $body, $extra);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            throw new S3Exception(sprintf('KIP_E_S3_PUT: S3 answered HTTP %d for %s.', $r['status'], $this->objectKey($key)));
        }
    }

    /**
     * What is stored under a key, or null when nothing is. The ETag is stripped of its quotes.
     *
     * @return array{etag: string, content_type: string, cache_control: string}|null
     * @throws S3Exception on any answer other than 200 or 404
     */
    public function head(string $key): ?array
    {
        $r = $this->call('HEAD', $key, '', []);
        if ($r['status'] === 404) {
            return null;
        }
        if ($r['status'] !== 200) {
            throw new S3Exception(sprintf('KIP_E_S3_HEAD: S3 answered HTTP %d for %s.', $r['status'], $this->objectKey($key)));
        }
        return [
            'etag' => trim($r['headers']['etag'] ?? '', '"'),
            'content_type' => $r['headers']['content-type'] ?? '',
            'cache_control' => $r['headers']['cache-control'] ?? '',
        ];
    }

    /**
     * The full signed request for one call, without sending it.
     *
     * @param array<string, string> $extra lowercase header name => value, signed along with the standard ones
     * @return array{url: string, headers: array<string, string>}
     */
    public function sign(string $method, string $key, string $body, array $extra = []): array
    {
        $objectKey = $this->objectKey($key);
        $host = $this->pathStyle ? $this->host : $this->bucket . '.' . $this->host;
        $uri = self::canonicalUri($this->pathStyle ? $this->bucket . '/' . $objectKey : $objectKey);
        $payload = hash('sha256', $body);
        $amzDate = gmdate('Ymd\THis\Z', ($this->clock)());
        $headers = $extra + ['host' => $host, 'x-amz-content-sha256' => $payload, 'x-amz-date' => $amzDate];
        $auth = self::authorization($method, $uri, [], $headers, $payload, $this->accessKey, $this->secretKey, $this->region, $amzDate);
        $send = [];
        foreach ($headers as $name => $value) {
            if ($name !== 'host') {
                $send[$name] = $value;
            }
        }
        $send['authorization'] = $auth;
        return ['url' => $this->scheme . '://' . $host . $uri, 'headers' => $send];
    }

    /**
     * The Authorization header value for one request (AWS Signature Version 4, service s3).
     * Every header in $headers is signed; names are lowercase.
     *
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    public static function authorization(
        string $method,
        string $canonicalUri,
        array $query,
        array $headers,
        string $payloadHash,
        string $accessKey,
        string $secretKey,
        string $region,
        string $amzDate,
    ): string {
        $date = substr($amzDate, 0, 8);
        $scope = "$date/$region/s3/aws4_request";
        $norm = [];
        foreach ($headers as $name => $value) {
            $norm[strtolower($name)] = trim((string) preg_replace('/\s+/', ' ', $value));
        }
        ksort($norm, SORT_STRING);
        $canonicalHeaders = '';
        foreach ($norm as $name => $value) {
            $canonicalHeaders .= "$name:$value\n";
        }
        $signed = implode(';', array_keys($norm));
        $pairs = [];
        foreach ($query as $k => $v) {
            $pairs[rawurlencode((string) $k)] = rawurlencode($v);
        }
        ksort($pairs, SORT_STRING);
        $canonicalQuery = implode('&', array_map(static fn(string $k, string $v): string => "$k=$v", array_keys($pairs), $pairs));
        $canonical = "$method\n$canonicalUri\n$canonicalQuery\n$canonicalHeaders\n$signed\n$payloadHash";
        $toSign = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canonical);
        $k = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
        $k = hash_hmac('sha256', $region, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $signature = hash_hmac('sha256', $toSign, $k);
        return "AWS4-HMAC-SHA256 Credential=$accessKey/$scope, SignedHeaders=$signed, Signature=$signature";
    }

    /** Every segment percent-encoded with uppercase hex, slashes kept, one leading slash. */
    public static function canonicalUri(string $path): string
    {
        return '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
    }

    /**
     * @param array<string, string> $extra
     * @return array{status: int, headers: array<string, string>}
     */
    private function call(string $method, string $key, string $body, array $extra): array
    {
        $req = $this->sign($method, $key, $body, $extra);
        return $this->transport->send($method, $req['url'], $req['headers'], $body);
    }

    private function objectKey(string $key): string
    {
        $key = ltrim($key, '/');
        return $this->prefix === '' ? $key : $this->prefix . '/' . $key;
    }
}
