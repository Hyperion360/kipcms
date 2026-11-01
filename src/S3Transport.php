<?php
declare(strict_types=1);

namespace Kip\Cms;

/** The HTTP seam under S3: one request, no state. Tests replace it with canned responses. */
interface S3Transport
{
    /**
     * @param array<string, string> $headers every header to send, already signed
     * @return array{status: int, headers: array<string, string>, body: string} response headers with lowercase names, and the response body (empty for HEAD and PUT)
     * @throws S3Exception when no response could be had at all
     */
    public function send(string $method, string $url, array $headers, string $body): array;
}
