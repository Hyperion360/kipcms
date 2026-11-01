<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

/** Where the finished files go. */
interface Destination
{
    /**
     * Stores one file unless the destination already holds identical bytes and metadata.
     *
     * @return bool true when written, false when skipped as identical
     * @throws BuildException when the file cannot be stored
     */
    public function put(File $file): bool;

    /**
     * Removes everything the destination holds that is not in $keep, the targets this build
     * produced. Never touches anything outside the destination root, never follows a symlink.
     *
     * @param list<string> $keep every target of this build
     * @param bool $dryRun list what would go and delete nothing
     * @return list<string> the removed (or, on a dry run, removable) targets, sorted
     * @throws BuildException when $keep is empty (that would delete everything) or the delete fails
     */
    public function prune(array $keep, bool $dryRun): array;

    /**
     * Refuses, before anything is written, when a prune here could delete files this tool does not own.
     *
     * @throws BuildException with a KIP_E_BUILD_PRUNE message saying what to change
     */
    public function assertPrunable(): void;

    /** Records that this tool built into the destination, which is what later lets a prune run. A dry run never calls it. */
    public function markBuilt(): void;

    /**
     * What a prune leaves alone on purpose (hosting files, version control, paths the owner listed) and that exists now.
     *
     * @return list<string> top-level targets, sorted
     */
    public function kept(): array;
}
