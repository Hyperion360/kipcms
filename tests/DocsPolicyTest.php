<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use PHPUnit\Framework\TestCase;

/** House rules for shipped prose: no em dashes, and competitors are named only in COMPARE.md. */
final class DocsPolicyTest extends TestCase
{
    private const COMPETITORS = '/\b(ghost|strapi|astro|hugo|starlight|wordpress|drupal|joomla|contentful|payload|storyblok|jekyll|eleventy|decap|statamic|grav|kirby|webflow|wix|squarespace)\b/i';

    /** @return list<string> absolute paths of every prose file the policy covers */
    private function prose(): array
    {
        $root = dirname(__DIR__);
        $files = [$root . '/README.md', $root . '/COMPARE.md', $root . '/llms.txt', $root . '/demo/README.md'];
        foreach (glob($root . '/docs/*.md') ?: [] as $f) {
            $files[] = $f;
        }
        return array_values(array_filter($files, 'is_file'));
    }

    public function testTheProseSetIsComplete(): void
    {
        $names = array_map('basename', $this->prose());
        foreach (['README.md', 'COMPARE.md', 'llms.txt', 'file-format.md', 'agent-quickstart.md', 'admin-guide.md', 'deployment.md', 'backup.md'] as $expected) {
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
