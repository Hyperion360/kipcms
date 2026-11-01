<?php
declare(strict_types=1);

namespace Kip\Cms\Tests\Support;

use Kip\Cms\S3Transport;

/** Records every request and answers from a queue; the suite never opens a socket. */
final class RecordingTransport implements S3Transport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    public array $calls = [];

    /** @param list<array{status: int, headers: array<string, string>, body?: string}> $answers */
    public function __construct(private array $answers)
    {
    }

    public function send(string $method, string $url, array $headers, string $body): array
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $a = array_shift($this->answers) ?? ['status' => 200, 'headers' => []];
        return $a + ['body' => ''];
    }
}
