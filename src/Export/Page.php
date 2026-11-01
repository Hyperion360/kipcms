<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

/**
 * One route the exporter will render: a URL path, its query, and the output format that decides
 * the file it lands in. Plain data; Exporter::targetPath() is the only thing that turns it into a path.
 */
final class Page
{
    /**
     * @param array<string, string> $query
     * @param int $expect the status the route answers with when it exists (200, or 404 for the error page)
     * @param string $requestPath what to ask the kernel for when it differs from the URL path (the 404 page is asked for a path that does not exist)
     */
    public function __construct(
        public readonly string $urlPath,
        public readonly string $format,
        public readonly array $query = [],
        public readonly int $expect = 200,
        private readonly string $requestPath = '',
    ) {
    }

    public function request(): string
    {
        return $this->requestPath === '' ? $this->urlPath : $this->requestPath;
    }

    /** The one-based page number of a paginated listing; 1 for everything else. */
    public function number(): int
    {
        $n = $this->query['page'] ?? '1';
        return ctype_digit($n) && (int) $n > 1 ? (int) $n : 1;
    }
}
