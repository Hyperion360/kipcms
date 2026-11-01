<?php
declare(strict_types=1);

namespace Kip\Cms\Tests\Seo;

use Kip\Cms\Seo\Meta;
use PHPUnit\Framework\TestCase;

final class MetaTest extends TestCase
{
    /** @return list<string> the tag identities in output order, e.g. "name=description" */
    private static function identities(string $html): array
    {
        preg_match_all('#<(meta|link) (name|property|rel)="([^"]+)"#', $html, $m, PREG_SET_ORDER);
        return array_map(static fn(array $x): string => $x[2] . '=' . $x[3], $m);
    }

    public function testPostTagSetWithImage(): void
    {
        $html = Meta::tags([
            'site_name' => 'Demo', 'title' => 'Alpha', 'description' => 'About Alpha', 'canonical' => 'https://x.test/blog/alpha',
            'type' => 'article', 'image' => 'https://x.test/media/a.jpg', 'published' => '2026-10-27T09:00:00+00:00', 'modified' => '2026-10-28T09:00:00+00:00',
        ]);
        self::assertSame([
            'name=description', 'rel=canonical', 'property=og:title', 'property=og:description', 'property=og:type', 'property=og:url',
            'property=og:site_name', 'property=og:image', 'name=twitter:card', 'property=article:published_time', 'property=article:modified_time',
        ], self::identities($html));
        self::assertStringContainsString('<meta property="og:type" content="article">', $html);
        self::assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $html);
        self::assertStringContainsString('<link rel="canonical" href="https://x.test/blog/alpha">', $html);
    }

    public function testPostWithoutImageFallsBackToSummaryCard(): void
    {
        $html = Meta::tags(['title' => 'A', 'description' => 'd', 'canonical' => 'https://x.test/a', 'type' => 'article', 'site_name' => 'S']);
        self::assertSame(
            ['name=description', 'rel=canonical', 'property=og:title', 'property=og:description', 'property=og:type', 'property=og:url', 'property=og:site_name', 'name=twitter:card'],
            self::identities($html)
        );
        self::assertStringContainsString('content="summary"', $html);
        self::assertStringNotContainsString('og:image', $html);
    }

    public function testListingPageTagSet(): void
    {
        $html = Meta::tags(['title' => 'Tag: cms', 'description' => 'A demo.', 'canonical' => 'https://x.test/tag/cms', 'site_name' => 'S']);
        self::assertSame(
            ['name=description', 'rel=canonical', 'property=og:title', 'property=og:description', 'property=og:type', 'property=og:url', 'property=og:site_name', 'name=twitter:card'],
            self::identities($html)
        );
        self::assertStringContainsString('<meta property="og:type" content="website">', $html);
        self::assertStringNotContainsString('article:', $html);
    }

    public function testNoindexEmitsRobotsMetaAndNothingElseChanges(): void
    {
        $base = ['title' => 'T', 'description' => 'd', 'canonical' => 'https://x.test/t', 'site_name' => 'S'];
        $on = self::identities(Meta::tags($base + ['noindex' => true]));
        $off = self::identities(Meta::tags($base + ['noindex' => false]));
        self::assertContains('name=robots', $on);
        self::assertNotContains('name=robots', $off);
        self::assertSame($off, array_values(array_diff($on, ['name=robots'])));
        self::assertStringContainsString('<meta name="robots" content="noindex">', Meta::tags($base + ['noindex' => true]));
    }

    public function testEmptyCanonicalAndDescriptionDropTheirTags(): void
    {
        $html = Meta::tags(['title' => 'Not Found', 'noindex' => true, 'site_name' => 'S']);
        self::assertSame(['name=robots', 'property=og:title', 'property=og:type', 'property=og:site_name', 'name=twitter:card'], self::identities($html));
    }

    public function testValuesAreEscaped(): void
    {
        $html = Meta::tags(['title' => '"><script>x</script>', 'description' => "It's <b>&", 'canonical' => 'https://x.test/?a=1&b="2"']);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringContainsString('content="It&#039;s &lt;b&gt;&amp;"', $html);
        self::assertStringContainsString('href="https://x.test/?a=1&amp;b=&quot;2&quot;"', $html);
    }

    public function testOutputIsDeterministic(): void
    {
        $in = ['title' => 'T', 'description' => 'd', 'canonical' => 'https://x.test/t'];
        self::assertSame(Meta::tags($in), Meta::tags($in));
    }
}
