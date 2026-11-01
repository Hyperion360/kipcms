<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

/** What one build did: files written, files skipped because the destination already had the same bytes, and warnings. */
final class BuildReport
{
    /**
     * @param list<string> $written targets
     * @param list<string> $warnings
     */
    public function __construct(
        public readonly array $written,
        public readonly int $skipped,
        public readonly array $warnings,
    ) {
    }

    public function total(): int
    {
        return count($this->written) + $this->skipped;
    }
}
