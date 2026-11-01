<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use PHPUnit\Framework\TestCase;

/** House rules for shipped prose: no em dashes, and competitors are named only in COMPARE.md. */
final class DocsPolicyTest extends TestCase
{
    private const COMPETITORS = '/\b(ghost|strapi|astro|hugo|starlight|wordpress|drupal|joomla|contentful|payload|storyblok|jekyll|eleventy|decap|statamic|grav|kirby|webflow|wix|squarespace)\b/i';

    /**
     * Shipped prose under $root: the top-level readme files, every Markdown file under docs/ at any
     * depth (except docs/superpowers, which is working notes), and the seed site's own content.
     *
     * @return list<string> absolute paths
     */
    public static function collect(string $root): array
    {
        $files = [$root . '/README.md', $root . '/COMPARE.md', $root . '/llms.txt', $root . '/demo/README.md'];
        foreach (['/docs', '/demo/content'] as $dir) {
            if (!is_dir($root . $dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $path = str_replace('\\', '/', $f->getPathname());
                if ($f->isFile() && str_ends_with($path, '.md') && !str_contains($path, '/docs/superpowers/')) {
                    $files[] = $path;
                }
            }
        }
        sort($files, SORT_STRING);
        return array_values(array_filter(array_unique($files), 'is_file'));
    }

    /** @return list<string> absolute paths of every prose file the policy covers */
    private function prose(): array
    {
        return self::collect(dirname(__DIR__));
    }

    public function testTheCollectorRecursesIntoNestedFoldersButSkipsWorkingNotes(): void
    {
        $root = sys_get_temp_dir() . '/kip-prose-' . bin2hex(random_bytes(4));
        foreach (['docs/guides/deep', 'docs/superpowers/plans', 'demo/content/docs'] as $d) {
            mkdir($root . '/' . $d, 0777, true);
        }
        foreach (['README.md', 'docs/top.md', 'docs/guides/deep/nested.md', 'docs/superpowers/plans/notes.md', 'demo/content/docs/page.md', 'docs/guides/skip.txt'] as $f) {
            file_put_contents($root . '/' . $f, "x\n");
        }
        try {
            $rel = array_map(static fn(string $p): string => substr($p, strlen($root) + 1), self::collect($root));
            self::assertContains('docs/guides/deep/nested.md', $rel);
            self::assertContains('docs/top.md', $rel);
            self::assertContains('demo/content/docs/page.md', $rel);
            self::assertNotContains('docs/superpowers/plans/notes.md', $rel);
            self::assertNotContains('docs/guides/skip.txt', $rel);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testTheProseSetIsComplete(): void
    {
        $names = array_map('basename', $this->prose());
        foreach (['README.md', 'COMPARE.md', 'llms.txt', 'file-format.md', 'agent-quickstart.md', 'admin-guide.md', 'deployment.md', 'backup.md', 'security.md'] as $expected) {
            self::assertContains($expected, $names);
        }
    }

    public function testNoEmDashesAnywhere(): void
    {
        foreach ($this->prose() as $file) {
            self::assertStringNotContainsString("\u{2014}", (string) file_get_contents($file), basename($file) . ' contains an em dash');
        }
    }

    public function testCompetitorsAreNamedOnlyInCompare(): void
    {
        foreach ($this->prose() as $file) {
            if (basename($file) === 'COMPARE.md') {
                continue;
            }
            self::assertSame(0, preg_match(self::COMPETITORS, (string) file_get_contents($file), $m), basename($file) . ' names a competitor: ' . ($m[0] ?? ''));
        }
    }

    public function testCompareDoesNameThem(): void
    {
        self::assertMatchesRegularExpression(self::COMPETITORS, (string) file_get_contents(dirname(__DIR__) . '/COMPARE.md'));
    }
}
