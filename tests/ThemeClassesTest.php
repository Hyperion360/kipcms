<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Site\Stylesheet;
use PHPUnit\Framework\TestCase;

/** Every class a view uses is styled by the stylesheet or listed as a hook in docs/design.md. */
final class ThemeClassesTest extends TestCase
{
    public function testEveryClassInTheViewsIsStyledOrDocumentedAsAHook(): void
    {
        $root = dirname(__DIR__);
        $css = Stylesheet::css();
        $doc = (string) file_get_contents($root . '/docs/design.md');
        $hooks = [];
        if (preg_match('~## Hooks.*?(?=\n## |\z)~s', $doc, $m)) {
            preg_match_all('~`\.([a-z][a-z0-9-]*)`~', $m[0], $h);
            $hooks = $h[1];
        }

        $used = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src/Site/views', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $src = (string) file_get_contents($f->getPathname());
            if (!str_contains($src, "<style") && preg_match_all('~class="([^"<>?]*)"~', $src, $m)) {
                foreach ($m[1] as $list) {
                    foreach (preg_split('/\s+/', trim($list)) ?: [] as $c) {
                        if ($c !== '') {
                            $used[$c] = $f->getFilename();
                        }
                    }
                }
            }
        }
        self::assertNotEmpty($used);
        foreach ($used as $class => $file) {
            $styled = preg_match('~\.' . preg_quote($class, '~') . '(?![a-z0-9-])~', $css) === 1;
            self::assertTrue($styled || in_array($class, $hooks, true), "class \"$class\" ($file) is neither in kipcms.css nor listed under Hooks in docs/design.md");
        }
    }
}
