<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Boot;
use PHPUnit\Framework\TestCase;

final class BootTest extends TestCase
{
    public function testVersionIsReported(): void
    {
        $this->assertNotSame('', Boot::version());
    }
}
