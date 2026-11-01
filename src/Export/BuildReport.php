<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

/** What one build did: files written, files skipped because the destination already had the same bytes, and warnings. */
final class BuildReport
{
    /**
     * @param list<string> $written targets
     * @param list<string> $warnings
     * @param list<string> $pruned targets deleted (or that a dry run would delete) because the build no longer produces them
     */
    public function __construct(
        public readonly array $written,
        public readonly int $skipped,
        public readonly array $warnings,
        public readonly array $pruned = [],
        public readonly bool $dryRun = false,
    ) {
    }

    public function total(): int
    {
        return count($this->written) + $this->skipped;
    }
}
