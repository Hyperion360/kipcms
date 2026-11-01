<?php
declare(strict_types=1);

namespace Kip\Cms;

final class Boot
{
    public const VERSION = '0.1.0-dev';

    public static function version(): string
    {
        return self::VERSION;
    }
}
