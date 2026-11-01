<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * The file behind `bin/kip cms:new`: a draft with the whole frontmatter skeleton, so an agent or
 * a person starts from every key the format knows. Optional keys are written as comments, which
 * the frontmatter parser skips, so the fresh file always loads and indexes as a draft.
 */
final class Skeleton
{
    /**
     * Creates the file and returns its path relative to the content directory.
     * Refuses to overwrite and refuses a slug the publish gate would reject.
     *
     * @throws \InvalidArgumentException for a bad type, slug or section
     * @throws \RuntimeException when the file already exists or cannot be written
     */
    public static function create(string $contentDir, string $type, string $slug, string $section = '', ?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if (!in_array($type, Validator::TYPES, true)) {
            throw new \InvalidArgumentException('type must be one of ' . implode(', ', Validator::TYPES));
        }
        if (preg_match('/^[a-z0-9-]+$/D', $slug) !== 1) {
            throw new \InvalidArgumentException("slug '$slug' may only contain a-z, 0-9 and hyphens");
        }
        if ($type === 'page' && in_array($slug, Validator::RESERVED_PAGE_SLUGS, true)) {
            throw new \InvalidArgumentException("'$slug' is a reserved route prefix and cannot be a page slug");
        }
        if ($type === 'docs' && preg_match(Validator::SEGMENT_RE, $section) !== 1) {
            throw new \InvalidArgumentException('a docs page needs --section=<name> (a-z, 0-9, hyphens and underscores)');
        }
        if ($type !== 'docs' && $section !== '') {
            throw new \InvalidArgumentException('--section only applies to docs pages');
        }

        $root = rtrim($contentDir, '/');
        $rel = match ($type) {
            'post' => 'posts/' . $now->format('Y-m-d') . "-$slug.md",
            'page' => "pages/$slug.md",
            'docs' => "docs/$section/$slug.md",
        };
        $abs = $root . '/' . $rel;
        if (file_exists($abs)) {
            throw new \RuntimeException("$rel already exists; nothing was changed");
        }
        $order = 1;
        if ($type === 'docs') {
            $order = count(glob($root . '/docs/' . $section . '/*.md') ?: []) + 1;
        }
        $dir = dirname($abs);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("cannot create directory $dir");
        }
        $bytes = self::render($type, $slug, $section, $order, $now);
        if (@file_put_contents($abs, $bytes, LOCK_EX) !== strlen($bytes)) {
            throw new \RuntimeException("cannot write $rel");
        }
        return $rel;
    }

    private static function render(string $type, string $slug, string $section, int $order, \DateTimeImmutable $now): string
    {
        $title = ucwords(str_replace('-', ' ', $slug));
        $lines = ['---', 'title: "' . $title . '"', "slug: $slug", "type: $type", 'status: draft'];
        if ($type === 'docs') {
            $lines[] = 'docs:';
            $lines[] = "  section: $section";
            $lines[] = "  order: $order";
        }
        $when = $now->format('Y-m-d\T09:00:00\Z');
        array_push(
            $lines,
            '# To publish: set status: published and fill in the lines below. Reindexing lists anything missing.',
            '# summary: "One sentence, 1 to 160 characters. It becomes the meta description."',
            '# author: danilo',
            "# published_at: $when",
            '# Bulk drops: stagger published_at across days with status: scheduled instead of publishing a thousand pages at once.',
        );
        if ($type === 'post') {
            array_push(
                $lines,
                '# tags: [one, two]',
                '# series: a-series-name',
                '# content_creation_method: written',
                '# search_term_targets: [a query this page should win]',
            );
        }
        array_push(
            $lines,
            '# updated_at: ' . $when,
            '# canonical: https://example.com/the-preferred-address',
            '# aliases: [/an/old/address]',
            '# noindex: true',
            '# og_image: media/' . $now->format('Y/m') . '/banner.jpg',
            '# schema_type: ' . ['post' => 'BlogPosting', 'page' => 'WebPage', 'docs' => 'TechArticle'][$type],
            '---',
            '',
            'Write the body in Markdown here.',
            '',
        );
        return implode("\n", $lines);
    }
}
