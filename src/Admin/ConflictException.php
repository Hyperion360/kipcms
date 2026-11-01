<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

/** The file on disk changed after the editor loaded it. Carries what is there now so the screen can show it. */
final class ConflictException extends \RuntimeException
{
    public function __construct(public readonly string $rel, public readonly string $currentRaw)
    {
        parent::__construct("KIP_E_EDIT_CONFLICT: $rel changed since it was opened");
    }

    public function currentHash(): string
    {
        return hash('sha256', $this->currentRaw);
    }
}
