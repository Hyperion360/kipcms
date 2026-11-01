<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * A small S3-compatible client: AWS Signature Version 4 with a hashed payload, zero dependencies.
 * Works against AWS S3, Cloudflare R2, Backblaze B2 and MinIO through a custom endpoint, in
 * path-style (endpoint/bucket/key, the default for custom endpoints) or virtual-host style
 * (bucket.endpoint/key, what AWS prefers). Only PutObject, HeadObject, ListObjectsV2 and
 * DeleteObjects exist, which is all a static export needs. The network sits behind an S3Transport, so tests never touch it.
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

    /** True when every key sits under a configured folder of the bucket. */
    public function hasPrefix(): bool
    {
        return $this->prefix !== '';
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
     * Every key under the configured prefix, relative to it, following ListObjectsV2 pagination.
     * Keys the store returns outside the prefix, or with a dot segment, are dropped.
     *
     * @return list<string>
     * @throws S3Exception on a non-200 answer
     */
    public function listKeys(): array
    {
        $out = [];
        $prefix = $this->prefix === '' ? '' : $this->prefix . '/';
        $token = null;
        do {
            $query = ['list-type' => '2'];
            if ($prefix !== '') {
                $query['prefix'] = $prefix;
            }
            if ($token !== null) {
                $query['continuation-token'] = $token;
            }
            $r = $this->call('GET', null, '', [], $query);
            if ($r['status'] !== 200) {
                throw new S3Exception(sprintf('KIP_E_S3_LIST: S3 answered HTTP %d when listing the bucket.', $r['status']));
            }
            preg_match_all('#<Key>(.*?)</Key>#s', $r['body'], $m);
            foreach ($m[1] as $raw) {
                $key = html_entity_decode($raw, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                if ($prefix !== '' && !str_starts_with($key, $prefix)) {
                    continue;
                }
                $rel = substr($key, strlen($prefix));
                if (self::unsafeKey($rel)) {
                    continue;
                }
                $out[] = $rel;
            }
            $token = null;
            if (str_contains($r['body'], '<IsTruncated>true</IsTruncated>')
                && preg_match('#<NextContinuationToken>(.*?)</NextContinuationToken>#s', $r['body'], $n) === 1) {
                $token = html_entity_decode($n[1], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            }
        } while ($token !== null);
        return $out;
    }

    /**
     * Deletes keys (relative to the prefix) with DeleteObjects, up to 1,000 per request.
     *
     * @param list<string> $keys
     * @throws S3Exception on an unsafe key, a non-2xx answer, or a per-key error in the answer
     */
    public function deleteKeys(array $keys): void
    {
        foreach ($keys as $k) {
            if (self::unsafeKey($k)) {
                throw new S3Exception("KIP_E_S3_DELETE: '$k' is not a key this client will delete.");
            }
        }
        foreach (array_chunk($keys, 1000) as $chunk) {
            $xml = '<?xml version="1.0" encoding="UTF-8"?><Delete><Quiet>true</Quiet>';
            foreach ($chunk as $k) {
                $xml .= '<Object><Key>' . htmlspecialchars($this->objectKey($k), ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</Key></Object>';
            }
            $xml .= '</Delete>';
            $r = $this->call('POST', null, $xml, ['content-type' => 'application/xml', 'content-md5' => base64_encode(md5($xml, true))], ['delete' => '']);
            if ($r['status'] < 200 || $r['status'] >= 300) {
                throw new S3Exception(sprintf('KIP_E_S3_DELETE: S3 answered HTTP %d for a delete request.', $r['status']));
            }
            if (preg_match('#<Error>.*?<Code>(.*?)</Code>#s', $r['body'], $m) === 1) {
                throw new S3Exception('KIP_E_S3_DELETE: S3 refused a delete (' . $m[1] . ').');
            }
        }
    }

    private static function unsafeKey(string $key): bool
    {
        return $key === '' || $key[0] === '/' || preg_match('#(^|/)\.\.(/|$)#D', $key) === 1 || preg_match('/[\x00-\x1f]/', $key) === 1;
    }

    /**
     * The full signed request for one call, without sending it. A null key addresses the bucket itself.
     *
     * @param array<string, string> $extra lowercase header name => value, signed along with the standard ones
     * @param array<string, string> $query
     * @return array{url: string, headers: array<string, string>}
     */
    public function sign(string $method, ?string $key, string $body, array $extra = [], array $query = []): array
    {
        $objectKey = $key === null ? '' : $this->objectKey($key);
        $host = $this->pathStyle ? $this->host : $this->bucket . '.' . $this->host;
        $uri = $key === null
            ? ($this->pathStyle ? '/' . rawurlencode($this->bucket) : '/')
            : self::canonicalUri($this->pathStyle ? $this->bucket . '/' . $objectKey : $objectKey);
        $payload = hash('sha256', $body);
        $amzDate = gmdate('Ymd\THis\Z', ($this->clock)());
        $headers = $extra + ['host' => $host, 'x-amz-content-sha256' => $payload, 'x-amz-date' => $amzDate];
        $auth = self::authorization($method, $uri, $query, $headers, $payload, $this->accessKey, $this->secretKey, $this->region, $amzDate);
        $send = [];
        foreach ($headers as $name => $value) {
            if ($name !== 'host') {
                $send[$name] = $value;
            }
        }
        $send['authorization'] = $auth;
        $qs = '';
        if ($query !== []) {
            $pairs = [];
            foreach ($query as $k => $v) {
                $pairs[rawurlencode((string) $k)] = rawurlencode($v);
            }
            ksort($pairs, SORT_STRING);
            $qs = '?' . implode('&', array_map(static fn(string $k, string $v): string => "$k=$v", array_keys($pairs), $pairs));
        }
        return ['url' => $this->scheme . '://' . $host . $uri . $qs, 'headers' => $send];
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
     * @param array<string, string> $query
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function call(string $method, ?string $key, string $body, array $extra, array $query = []): array
    {
        $req = $this->sign($method, $key, $body, $extra, $query);
        return $this->transport->send($method, $req['url'], $req['headers'], $body);
    }

    private function objectKey(string $key): string
    {
        $key = ltrim($key, '/');
        return $this->prefix === '' ? $key : $this->prefix . '/' . $key;
    }
}
