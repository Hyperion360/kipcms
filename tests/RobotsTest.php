<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Robots;
use PHPUnit\Framework\TestCase;

final class RobotsTest extends TestCase
{
    public function testAllowsAllAndReferencesTheAbsoluteSitemap(): void
    {
        self::assertSame("User-agent: *\nAllow: /\n\nSitemap: https://x.test/sitemap.xml\n", Robots::txt('https://x.test/'));
        self::assertStringNotContainsString('Sitemap', Robots::txt(''));
    }
}
