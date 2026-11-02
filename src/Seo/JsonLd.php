<?php
declare(strict_types=1);

namespace Kip\Cms\Seo;

/**
 * Schema.org JSON-LD, one `@graph` block per page. Pure: an array in, a graph
 * (or the finished script tag) out, so tests assert exact graphs.
 *
 * Input keys (all strings unless noted):
 *   kind        home | post | page | docs | collection | author | search
 *   base        site origin without trailing slash, e.g. https://example.com
 *   site        site name
 *   description page description
 *   org         {type: Organization|Person, name: string, logo?: absolute URL, same_as?: list<string>}; the publisher.
 *               The logo is `logo` (an ImageObject) on an Organization and `image` on a Person.
 *   url         absolute canonical URL of this page
 *   title, published, modified (ISO 8601), image (absolute URL)
 *   schema_type optional override for the post or docs node (ignored unless a plain type name)
 *   author      {id, name, url, same_as: list<string>, bio}; id builds the stable @id
 *   crumbs      list of {name, url}, in order, shown as a BreadcrumbList
 *
 * Identity anchors: the author Person is `<base>/author/<id>#person` on every
 * page that mentions it, and the publisher is `<base>/#publisher`.
 */
final class JsonLd
{
    private const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public static function graph(array $in): array
    {
        $kind = self::str($in, 'kind');
        $nodes = match ($kind) {
            'home' => [self::website($in), self::publisher($in)],
            'post' => self::article($in, 'BlogPosting'),
            'docs' => self::article($in, 'TechArticle'),
            'author' => [self::person($in)],
            'collection' => [self::webPage($in, 'CollectionPage')],
            default => [self::webPage($in, 'WebPage')],
        };
        $crumbs = $kind === 'home' || $kind === 'author' ? null : self::crumbs($in);
        if ($crumbs !== null) {
            $nodes[] = $crumbs;
        }
        return ['@context' => 'https://schema.org', '@graph' => $nodes];
    }

    /**
     * The graph as JSON that is safe inside a script element: `<`, `>`, `&`,
     * quotes and every non-ASCII character are \u-escaped, so no title can
     * close the tag or open a comment.
     *
     * @param array<string, mixed> $in
     */
    public static function json(array $in): string
    {
        return json_encode(self::graph($in), self::FLAGS);
    }

    /** @param array<string, mixed> $in */
    public static function script(array $in): string
    {
        return '  <script type="application/ld+json">' . self::json($in) . "</script>\n";
    }

    /**
     * The path author pages hang off. `author_root` is "" when the site has no author pages.
     *
     * @param array<string, mixed> $in
     */
    private static function authorRoot(array $in): string
    {
        $root = $in['author_root'] ?? '/author';
        return is_string($root) && $root !== '' ? $root : '/author';
    }

    /**
     * The search page path for the site-search action; "" leaves the action out.
     *
     * @param array<string, mixed> $in
     */
    private static function searchPath(array $in): string
    {
        $p = $in['search_path'] ?? '/search';
        return is_string($p) ? $p : '/search';
    }

    /** @param array<string, mixed> $in */
    public static function authorId(array $in): string
    {
        $a = is_array($in['author'] ?? null) ? $in['author'] : [];
        return self::str($in, 'base') . self::authorRoot($in) . '/' . self::str($a, 'id') . '#person';
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function website(array $in): array
    {
        $base = self::str($in, 'base');
        return self::clean([
            '@type' => 'WebSite',
            '@id' => $base . '/#website',
            'url' => $base . '/',
            'name' => self::str($in, 'site'),
            'description' => self::str($in, 'description'),
            'publisher' => ['@id' => self::publisherId($in)],
            'potentialAction' => self::searchPath($in) === '' ? [] : [
                '@type' => 'SearchAction',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => $base . self::searchPath($in) . '?q={search_term_string}'],
                'query-input' => 'required name=search_term_string',
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function publisher(array $in): array
    {
        $org = is_array($in['org'] ?? null) ? $in['org'] : [];
        $type = self::str($org, 'type') === 'Person' ? 'Person' : 'Organization';
        $name = self::str($org, 'name');
        $logo = self::str($org, 'logo');
        $same = [];
        foreach (is_array($org['same_as'] ?? null) ? $org['same_as'] : [] as $s) {
            if (is_string($s) && $s !== '') {
                $same[] = $s;
            }
        }
        return self::clean([
            '@type' => $type,
            '@id' => self::publisherId($in),
            'name' => $name !== '' ? $name : self::str($in, 'site'),
            'url' => self::str($in, 'base') . '/',
            'logo' => $type === 'Organization' && $logo !== '' ? ['@type' => 'ImageObject', 'url' => $logo] : '',
            'image' => $type === 'Person' ? $logo : '',
            'sameAs' => array_values(array_unique($same)),
        ]);
    }

    /** @param array<string, mixed> $in */
    private static function publisherId(array $in): string
    {
        return self::str($in, 'base') . '/#publisher';
    }

    /**
     * @param array<string, mixed> $in
     * @return list<array<string, mixed>>
     */
    private static function article(array $in, string $default): array
    {
        $type = self::str($in, 'schema_type');
        $type = preg_match('/^[A-Z][A-Za-z]{1,40}$/D', $type) === 1 ? $type : $default;
        $url = self::str($in, 'url');
        $author = is_array($in['author'] ?? null) && self::str($in['author'], 'id') !== '' && self::str($in['author'], 'name') !== '';
        $image = self::str($in, 'image');
        $node = self::clean([
            '@type' => $type,
            '@id' => $url . '#article',
            'headline' => self::str($in, 'title'),
            'description' => self::str($in, 'description'),
            'datePublished' => self::str($in, 'published'),
            'dateModified' => self::str($in, 'modified') !== '' ? self::str($in, 'modified') : self::str($in, 'published'),
            'author' => $author ? ['@id' => self::authorId($in)] : '',
            'publisher' => ['@id' => self::publisherId($in)],
            'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $url],
            'image' => $image !== '' ? [$image] : '',
        ]);
        $nodes = [$node];
        if ($author) {
            $nodes[] = self::person($in);
        }
        $nodes[] = self::publisher($in);
        return $nodes;
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function person(array $in): array
    {
        $a = is_array($in['author'] ?? null) ? $in['author'] : [];
        $same = [];
        foreach (is_array($a['same_as'] ?? null) ? $a['same_as'] : [] as $s) {
            if (is_string($s) && $s !== '') {
                $same[] = $s;
            }
        }
        if (self::str($a, 'url') !== '') {
            $same[] = self::str($a, 'url');
        }
        return self::clean([
            '@type' => 'Person',
            '@id' => self::authorId($in),
            'name' => self::str($a, 'name'),
            'url' => ($in['author_root'] ?? '/author') === '' ? '' : self::str($in, 'base') . self::authorRoot($in) . '/' . self::str($a, 'id'),
            'description' => self::str($a, 'bio'),
            'sameAs' => array_values(array_unique($same)),
        ]);
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function webPage(array $in, string $type): array
    {
        $url = self::str($in, 'url');
        return self::clean([
            '@type' => $type,
            '@id' => $url . '#webpage',
            'url' => $url,
            'name' => self::str($in, 'title'),
            'description' => self::str($in, 'description'),
            'isPartOf' => ['@id' => self::str($in, 'base') . '/#website'],
        ]);
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>|null
     */
    private static function crumbs(array $in): ?array
    {
        $items = [];
        foreach (is_array($in['crumbs'] ?? null) ? $in['crumbs'] : [] as $c) {
            if (is_array($c)) {
                $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'name' => self::str($c, 'name'), 'item' => self::str($c, 'url')];
            }
        }
        if ($items === []) {
            return null;
        }
        return ['@type' => 'BreadcrumbList', '@id' => self::str($in, 'url') . '#breadcrumb', 'itemListElement' => $items];
    }

    /**
     * Drop empty values so absent fields never appear as "" or [].
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private static function clean(array $node): array
    {
        return array_filter($node, static fn(mixed $v): bool => $v !== '' && $v !== []);
    }

    /** @param array<array-key, mixed> $a */
    private static function str(array $a, string $k): string
    {
        return is_string($a[$k] ?? null) ? $a[$k] : '';
    }
}
