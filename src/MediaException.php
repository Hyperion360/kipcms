<?php
declare(strict_types=1);

namespace Kip\Cms;

/** A media upload or edit that was refused. The message is safe to show to the person who tried it. */
final class MediaException extends \RuntimeException
{
}
