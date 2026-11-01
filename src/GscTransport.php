<?php
declare(strict_types=1);

namespace Kip\Cms;

/** The HTTP seam under GscApiSource: one POST, no state. Tests replace it with canned responses. */
interface GscTransport
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws GscException when no response could be had at all
     */
    public function post(string $url, array $headers, string $body): array;
}
