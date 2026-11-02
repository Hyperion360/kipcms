<?php
declare(strict_types=1);

namespace Kip\Cms\Site;

use Kip\Cms\Iso8601;
use Kip\Cms\Seo\JsonLd;
use Kip\Cms\Seo\Meta;
use Kip\Cms\Settings;
use Kip\Http\Request;

/**
 * Turns a page's data into its head block: meta tags plus one JSON-LD script.
 * Each page-type method returns a small descriptor; block() renders it.
 * Everything comes from the index row, the settings file and the request path
 * (never the Host header, so a cached page cannot be poisoned), which keeps
 * the block identical across cache hits.
 *
 * Without a base_url in settings.json there is no absolute URL to give, so
 * canonical, og:url and JSON-LD are omitted and only the safe tags remain.
 */
final class Head
{
    public function __construct(private readonly Settings $settings, private readonly Request $request, private readonly Urls $urls)
    {
    }

    /** @return array<string, mixed> */
    public function home(int $page, ?string $base = null): array
    {
        $isHome = ($base ?? $this->urls->home()) === $this->urls->home();
        return $this->paged([
            'kind' => $isHome ? 'home' : 'collection', 'title' => $isHome ? $this->settings->name() : 'Blog',
            'crumbs' => $isHome ? [] : $this->crumbs(['Home', $this->urls->home()], ['Blog', $this->urls->blog()]),
        ], $page, $isHome ? 'Latest Posts' : null);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function post(array $row): array
    {
        $author = [
            'name' => self::s($row, 'author_name'), 'bio' => self::s($row, 'author_bio'), 'url' => self::s($row, 'author_url'),
            'meta' => $row['author_meta'] ?? null,
        ];
        return $this->article('post', $row, $this->crumbs(['Home', $this->urls->home()], ['Blog', $this->urls->blog()])) + [
            'author' => $this->person(self::s($row, 'author'), $author),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function page(array $row): array
    {
        $d = $this->article('page', $row, $this->crumbs(['Home', $this->urls->home()]));
        $d['type'] = 'website';
        return $d;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function docs(array $row): array
    {
        return $this->article('docs', $row, $this->crumbs(['Home', $this->urls->home()], ['Docs', $this->urls->docs()], [self::s($row, 'docs_section'), $this->urls->docs()]));
    }

    /** @return array<string, mixed> */
    public function docsIndex(): array
    {
        return ['kind' => 'collection', 'title' => 'Docs', 'crumbs' => $this->crumbs(['Home', $this->urls->home()], ['Docs', $this->urls->docs()])];
    }

    /** @return array<string, mixed> */
    public function tag(string $tag, int $page): array
    {
        return $this->paged(['kind' => 'collection', 'title' => "Tag: $tag", 'crumbs' => $this->crumbs(['Home', $this->urls->home()], ['Blog', $this->urls->blog()], ["Tag: $tag", $this->urls->tag($tag)])], $page);
    }

    /**
     * @param array<string, mixed> $row an authors row (Query::author)
     * @return array<string, mixed>
     */
    public function author(array $row, int $page = 1): array
    {
        $person = $this->person(self::s($row, 'id'), $row);
        return $this->paged(['kind' => 'author', 'title' => self::s($row, 'name'), 'description' => mb_substr(self::s($row, 'bio'), 0, 160), 'author' => $person], $page);
    }

    /**
     * Past the first page of a listing, the title and description say which page it is, so the pages of
     * one listing are not duplicates of each other in a search result. Page one is unchanged.
     *
     * @param array<string, mixed> $d
     * @param string|null $title replaces the descriptor title on pages past the first (the home page lists posts, so its site name is no help)
     * @return array<string, mixed>
     */
    private function paged(array $d, int $page, ?string $title = null): array
    {
        if ($page <= 1) {
            return $d;
        }
        $d['title'] = ($title ?? self::s($d, 'title')) . " (Page $page)";
        $base = self::s($d, 'description');
        $d['description'] = trim("Page $page. " . ($base !== '' ? $base : $this->settings->description()));
        return $d;
    }

    /**
     * Breadcrumb pairs, leaving out any ancestor whose surface is not mounted.
     *
     * @param array{0: string, 1: string|null} ...$pairs
     * @return list<array{0: string, 1: string}>
     */
    private function crumbs(array ...$pairs): array
    {
        $out = [];
        foreach ($pairs as [$name, $path]) {
            if ($path !== null) {
                $out[] = [$name, $path];
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function search(string $title): array
    {
        return ['kind' => 'search', 'title' => $title, 'noindex' => true, 'crumbs' => $this->crumbs(['Home', $this->urls->home()], [$title, $this->request->path])];
    }

    /** Error pages: never indexed, no canonical, no structured data. */
    public function notFound(): string
    {
        return $this->block(['kind' => 'none', 'title' => 'Not Found', 'noindex' => true, 'no_canonical' => true]);
    }

    /** @param array<string, mixed> $d a descriptor from one of the page-type methods */
    public function block(array $d): string
    {
        $base = $this->settings->baseUrl();
        $tz = $this->settings->timezone();
        $site = $this->settings->name();
        $path = $this->request->path;
        $url = '';
        if ($base !== '' && ($d['no_canonical'] ?? false) !== true) {
            $explicit = is_string($d['canonical'] ?? null) ? $d['canonical'] : '';
            $url = preg_match('#^https?://#', $explicit) === 1 ? $explicit : $base . ($path === '/' ? '/' : $path);
        }
        $title = is_string($d['title'] ?? null) && $d['title'] !== '' ? $d['title'] : $site;
        $desc = is_string($d['description'] ?? null) && $d['description'] !== '' ? $d['description'] : $this->settings->description();
        $image = is_string($d['og_image'] ?? null) && $d['og_image'] !== '' && $base !== ''
            ? (preg_match('#^https?://#', $d['og_image']) === 1 ? $d['og_image'] : $base . '/' . ltrim($d['og_image'], '/'))
            : '';
        $published = is_string($d['published'] ?? null) && $d['published'] !== '' ? (Iso8601::inZone($d['published'], $tz) ?? '') : '';
        $modified = is_string($d['modified'] ?? null) && $d['modified'] !== '' ? (Iso8601::inZone($d['modified'], $tz) ?? '') : '';
        if ($modified === '') {
            $modified = $published;
        }
        $noindex = ($d['noindex'] ?? false) === true;

        $html = Meta::tags([
            'site_name' => $site, 'title' => $title, 'description' => $desc, 'canonical' => $url, 'noindex' => $noindex,
            'type' => is_string($d['type'] ?? null) ? $d['type'] : '', 'image' => $image, 'published' => $published, 'modified' => $modified,
        ]);
        if ($url === '' || ($d['kind'] ?? 'none') === 'none') {
            return $html;
        }

        $crumbs = [];
        foreach (is_array($d['crumbs'] ?? null) ? $d['crumbs'] : [] as $c) {
            if (is_array($c) && is_string($c[0] ?? null) && is_string($c[1] ?? null)) {
                $crumbs[] = ['name' => $c[0], 'url' => $base . ($c[1] === '/' ? '/' : $c[1])];
            }
        }
        $kind = (string) $d['kind'];
        return $html . JsonLd::script([
            'kind' => $kind, 'base' => $base, 'site' => $site, 'description' => $desc, 'url' => $url, 'title' => $title,
            'org' => ['type' => $this->settings->orgType(), 'name' => $this->settings->orgName(), 'logo' => $this->settings->logo(), 'same_as' => $this->settings->sameAs()],
            'published' => $published, 'modified' => $modified, 'image' => $image,
            'schema_type' => is_string($d['schema_type'] ?? null) ? $d['schema_type'] : '',
            'author' => is_array($d['author'] ?? null) ? $d['author'] : [], 'crumbs' => $crumbs,
            'author_root' => $this->urls->authorRoot() ?? '', 'search_path' => $this->urls->search() ?? '',
        ]);
    }

    /**
     * The Person descriptor JsonLd expects, or [] when the author is unknown.
     *
     * @param array<string, mixed> $fields name, bio, url (and meta) of the author
     * @return array<string, mixed>
     */
    private function person(string $id, array $fields): array
    {
        $name = self::s($fields, 'name');
        if ($id === '' || $name === '') {
            return [];
        }
        $meta = $this->decode($fields['meta'] ?? null);
        return ['id' => $id, 'name' => $name, 'url' => self::s($fields, 'url'), 'bio' => self::s($fields, 'bio'), 'same_as' => is_array($meta['same_as'] ?? null) ? $meta['same_as'] : []];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array{0: string, 1: string}> $crumbs ancestors; the page itself is appended
     * @return array<string, mixed>
     */
    private function article(string $kind, array $row, array $crumbs): array
    {
        $meta = $this->decode($row['meta'] ?? null);
        $title = self::s($row, 'title');
        return [
            'kind' => $kind,
            'type' => 'article',
            'title' => $title,
            'description' => self::s($row, 'summary'),
            'noindex' => (int) ($row['noindex'] ?? 0) === 1,
            'og_image' => self::s($row, 'og_image'),
            'published' => self::s($row, 'published_at_utc'),
            'modified' => self::s($row, 'updated_at'),
            'canonical' => is_string($meta['canonical'] ?? null) ? $meta['canonical'] : '',
            'schema_type' => is_string($meta['schema_type'] ?? null) ? $meta['schema_type'] : '',
            'crumbs' => [...$crumbs, [$title, $this->request->path]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $json): array
    {
        $d = is_string($json) ? json_decode($json, true) : $json;
        return is_array($d) ? $d : [];
    }

    /** @param array<string, mixed> $row */
    private static function s(array $row, string $key): string
    {
        return is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';
    }
}
