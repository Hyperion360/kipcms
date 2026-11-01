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
}
