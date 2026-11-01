<?php
declare(strict_types=1);

namespace Kip\Cms\Tests\Seo;

use Kip\Cms\Seo\JsonLd;
use PHPUnit\Framework\TestCase;

final class JsonLdTest extends TestCase
{
    private const BASE = 'https://x.test';

    /** @return array<string, mixed> */
    private static function post(array $over = []): array
    {
        return $over + [
            'kind' => 'post', 'base' => self::BASE, 'site' => 'Demo', 'org' => ['type' => 'Organization', 'name' => 'Demo Co'],
            'url' => self::BASE . '/blog/alpha', 'title' => 'Alpha', 'description' => 'About Alpha',
            'published' => '2026-10-27T09:00:00+00:00', 'modified' => '2026-10-28T10:00:00+00:00',
            'author' => ['id' => 'danilo', 'name' => 'Danilo', 'url' => 'https://example.com', 'same_as' => ['https://social.test/danilo']],
            'crumbs' => [['name' => 'Home', 'url' => self::BASE . '/'], ['name' => 'Blog', 'url' => self::BASE . '/blog'], ['name' => 'Alpha', 'url' => self::BASE . '/blog/alpha']],
        ];
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, array<string, mixed>> graph nodes keyed by @type
     */
    private static function nodes(array $in): array
    {
        $decoded = json_decode(JsonLd::json($in), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('https://schema.org', $decoded['@context']);
        $byType = [];
        foreach ($decoded['@graph'] as $n) {
            $byType[$n['@type']] = $n;
        }
        return $byType;
    }

    public function testBlogPostingCarriesTheRequiredFields(): void
    {
        $n = self::nodes(self::post())['BlogPosting'];
        self::assertSame('Alpha', $n['headline']);
        self::assertSame('About Alpha', $n['description']);
        self::assertSame('2026-10-27T09:00:00+00:00', $n['datePublished']);
        self::assertSame('2026-10-28T10:00:00+00:00', $n['dateModified']);
        self::assertSame(['@id' => self::BASE . '/author/danilo#person'], $n['author']);
        self::assertSame(['@id' => self::BASE . '/#publisher'], $n['publisher']);
        self::assertArrayNotHasKey('image', $n);
    }

    public function testImageAppearsOnlyWhenSet(): void
    {
        $n = self::nodes(self::post(['image' => self::BASE . '/media/a.jpg']))['BlogPosting'];
        self::assertSame([self::BASE . '/media/a.jpg'], $n['image']);
    }

    public function testModifiedFallsBackToPublished(): void
    {
        $in = self::post();
        unset($in['modified']);
        self::assertSame('2026-10-27T09:00:00+00:00', self::nodes($in)['BlogPosting']['dateModified']);
    }

    public function testSchemaTypeOverrideAppliesOnlyForPlainTypeNames(): void
    {
        self::assertArrayHasKey('NewsArticle', self::nodes(self::post(['schema_type' => 'NewsArticle'])));
        self::assertArrayHasKey('BlogPosting', self::nodes(self::post(['schema_type' => 'x"},{"@type":"Evil'])));
    }

    public function testBreadcrumbListKeepsOrderAndPositions(): void
    {
        $list = self::nodes(self::post())['BreadcrumbList']['itemListElement'];
        self::assertSame(['Home', 'Blog', 'Alpha'], array_column($list, 'name'));
        self::assertSame([1, 2, 3], array_column($list, 'position'));
        self::assertSame([self::BASE . '/', self::BASE . '/blog', self::BASE . '/blog/alpha'], array_column($list, 'item'));
    }

    public function testAuthorIdIsTheSameOnPostAndAuthorPages(): void
    {
        $author = ['id' => 'danilo', 'name' => 'Danilo', 'url' => 'https://example.com', 'same_as' => ['https://social.test/danilo']];
        $onPost = self::nodes(self::post())['Person'];
        $onAuthor = self::nodes(['kind' => 'author', 'base' => self::BASE, 'url' => self::BASE . '/author/danilo', 'author' => $author])['Person'];
        self::assertSame(self::BASE . '/author/danilo#person', $onPost['@id']);
        self::assertSame($onPost['@id'], $onAuthor['@id']);
        self::assertSame(['https://social.test/danilo', 'https://example.com'], $onAuthor['sameAs']);
        self::assertSame(self::BASE . '/author/danilo', $onAuthor['url']);
        self::assertSame('Danilo', $onAuthor['name']);
    }

    public function testPostWithoutAuthorOmitsAuthorAndPerson(): void
    {
        $n = self::nodes(self::post(['author' => []]));
        self::assertArrayNotHasKey('author', $n['BlogPosting']);
        self::assertArrayNotHasKey('Person', $n);
    }

    public function testHomeGraphHasWebSiteSearchActionAndFlipsPublisherType(): void
    {
        $home = ['kind' => 'home', 'base' => self::BASE, 'site' => 'Demo', 'description' => 'A demo.', 'url' => self::BASE . '/'];
        $org = self::nodes($home + ['org' => ['type' => 'Organization', 'name' => 'Demo Co']]);
        self::assertArrayHasKey('Organization', $org);
        self::assertArrayNotHasKey('Person', $org);
        self::assertSame('Demo Co', $org['Organization']['name']);
        $solo = self::nodes($home + ['org' => ['type' => 'Person', 'name' => 'Danilo']]);
        self::assertArrayHasKey('Person', $solo);
        self::assertArrayNotHasKey('Organization', $solo);
        self::assertSame($org['Organization']['@id'], $solo['Person']['@id']);

        $site = $org['WebSite'];
        self::assertSame(self::BASE . '/search?q={search_term_string}', $site['potentialAction']['target']['urlTemplate']);
        self::assertSame('SearchAction', $site['potentialAction']['@type']);
        self::assertSame('required name=search_term_string', $site['potentialAction']['query-input']);
        self::assertArrayNotHasKey('BreadcrumbList', $org);
    }

    public function testPageCollectionAndDocsKinds(): void
    {
        $crumbs = [['name' => 'Home', 'url' => self::BASE . '/'], ['name' => 'About', 'url' => self::BASE . '/about']];
        $page = self::nodes(['kind' => 'page', 'base' => self::BASE, 'url' => self::BASE . '/about', 'title' => 'About', 'crumbs' => $crumbs]);
        self::assertSame(['WebPage', 'BreadcrumbList'], array_keys($page));
        $coll = self::nodes(['kind' => 'collection', 'base' => self::BASE, 'url' => self::BASE . '/tag/cms', 'title' => 'Tag: cms', 'crumbs' => $crumbs]);
        self::assertSame(['CollectionPage', 'BreadcrumbList'], array_keys($coll));
        $docsCrumbs = [['name' => 'Home', 'url' => '/'], ['name' => 'Docs', 'url' => '/docs'], ['name' => 'guide', 'url' => '/docs'], ['name' => 'Install', 'url' => '/docs/guide/install']];
        $docs = self::nodes(['kind' => 'docs', 'base' => self::BASE, 'url' => self::BASE . '/docs/guide/install', 'title' => 'Install', 'crumbs' => $docsCrumbs]);
        self::assertArrayHasKey('TechArticle', $docs);
        self::assertSame(['Home', 'Docs', 'guide', 'Install'], array_column($docs['BreadcrumbList']['itemListElement'], 'name'));
    }

    public function testHostileTitlesCannotBreakOutOfTheScriptTag(): void
    {
        $hostile = ['</script><script>alert(1)</script>', '<!-- x', '--> <img src=x onerror=alert(1)>', '<scr' . 'ipt>', "a\u{2028}b & \"q\" 'r'", "\xC3\x28 bad utf8"];
        foreach ($hostile as $title) {
            $html = JsonLd::script(self::post(['title' => $title, 'description' => $title, 'author' => ['id' => 'a', 'name' => $title, 'bio' => $title]]));
            self::assertSame(1, substr_count($html, '</script>'), $title);
            self::assertSame(1, substr_count($html, '<script'), $title);
            $inner = substr($html, strlen('  <script type="application/ld+json">'), -strlen("</script>\n"));
            self::assertStringNotContainsString('<', $inner, $title);
            self::assertStringNotContainsString('>', $inner, $title);
            self::assertStringNotContainsString('<!--', $inner, $title);
            $decoded = json_decode($inner, true, flags: JSON_THROW_ON_ERROR);
            if (!str_contains($title, "\xC3\x28")) {
                self::assertSame($title, $decoded['@graph'][0]['headline']);
            }
        }
    }

    public function testScriptWrapsOneLdJsonBlockOnItsOwnLine(): void
    {
        $html = JsonLd::script(self::post());
        self::assertStringStartsWith('  <script type="application/ld+json">{', $html);
        self::assertStringEndsWith("}</script>\n", $html);
    }

    public function testPublisherCarriesLogoAndSameAsWhenGiven(): void
    {
        $home = ['kind' => 'home', 'base' => self::BASE, 'site' => 'Demo', 'description' => 'A demo.', 'url' => self::BASE . '/'];
        $org = ['type' => 'Organization', 'name' => 'Demo Co', 'logo' => 'https://x.test/logo.png', 'same_as' => ['https://social.test/demo', '', 7, 'https://social.test/demo']];
        $n = self::nodes($home + ['org' => $org]);
        self::assertSame(['@type' => 'ImageObject', 'url' => 'https://x.test/logo.png'], $n['Organization']['logo']);
        self::assertSame(['https://social.test/demo'], $n['Organization']['sameAs']);

        $solo = self::nodes($home + ['org' => ['type' => 'Person'] + $org]);
        self::assertSame('https://x.test/logo.png', $solo['Person']['image']);
        self::assertArrayNotHasKey('logo', $solo['Person']);
        self::assertSame(['https://social.test/demo'], $solo['Person']['sameAs']);

        $bare = self::nodes($home + ['org' => ['type' => 'Organization', 'name' => 'Demo Co']]);
        self::assertArrayNotHasKey('logo', $bare['Organization']);
        self::assertArrayNotHasKey('sameAs', $bare['Organization']);
    }

    public function testPublisherLinksCannotBreakOutOfTheScriptTag(): void
    {
        $html = JsonLd::script(self::post(['org' => ['type' => 'Organization', 'name' => 'Demo Co', 'logo' => 'https://x.test/a"></script><script>alert(1)</script>.png', 'same_as' => ['https://x.test/</script><b>']]]));
        self::assertSame(1, substr_count($html, '</script>'), 'only the closing tag of the block itself');
        self::assertStringNotContainsString('<b>', $html);
    }
}
