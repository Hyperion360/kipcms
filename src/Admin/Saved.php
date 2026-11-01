<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

/** The outcome of a write: whether the file changed, and the hash of what is on disk now. */
final class Saved
{
    public function __construct(public readonly bool $changed, public readonly string $hash)
    {
    }
}
