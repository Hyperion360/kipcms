<?php
declare(strict_types=1);

namespace Kip\Cms;

/** A redirect that was refused: a bad path, a self-redirect or a loop. The message is safe to print. */
final class RedirectException extends \RuntimeException
{
}
