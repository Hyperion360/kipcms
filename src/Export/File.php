<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

/** One output file: where it goes, its bytes (held, or read from a source file on demand) and how it is served. */
final class File
{
    public function __construct(
        public readonly string $target,
        public readonly string $contentType,
        public readonly string $cacheControl,
        private readonly ?string $body = null,
        private readonly ?string $source = null,
    ) {
    }

    public function bytes(): string
    {
        if ($this->body !== null) {
            return $this->body;
        }
        $raw = $this->source === null ? false : file_get_contents($this->source);
        if ($raw === false) {
            throw new BuildException('KIP_E_BUILD_READ: cannot read ' . ($this->source ?? $this->target) . '.');
        }
        return $raw;
    }
}
