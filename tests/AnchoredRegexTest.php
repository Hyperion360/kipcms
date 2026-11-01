<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use PHPUnit\Framework\TestCase;

/** A validating preg_match that ends in $ must carry the D flag, or "x\n" passes as "x". */
final class AnchoredRegexTest extends TestCase
{
    public function testEveryEndAnchoredMatchUsesTheDollarEndOnlyFlag(): void
    {
        $root = dirname(__DIR__);
        $bad = [];
        foreach (['src', 'demo'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f instanceof \SplFileInfo || $f->getExtension() !== 'php' || str_contains($f->getPathname(), '/vendor/')) {
                    continue;
                }
                foreach (file($f->getPathname()) ?: [] as $n => $line) {
                    if (preg_match('/preg_match\w*\(.*\$([\/#~])[a-zA-Z]*[\'"]/', $line, $m) === 1
                        && preg_match('/\$' . preg_quote($m[1], '/') . '[a-zA-Z]*D[\'"]/', $line) !== 1) {
                        $bad[] = substr($f->getPathname(), strlen($root) + 1) . ':' . ($n + 1);
                    }
                }
            }
        }
        self::assertSame([], $bad, 'add the D flag to these patterns');
    }
}
