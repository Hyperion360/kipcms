<?php
declare(strict_types=1);

namespace Kip\Cms\Site;

/**
 * Where each public surface of the site lives. This is the one class that turns a route into a
 * string: the router registration, canonical and JSON-LD addresses, sitemap, feed, robots,
 * pagination, search form, redirects, static export and the layout nav all ask it, so mounting
 * the site under a prefix (or leaving a surface out) changes every address together.
 *
 * Options (the `cms` key of the app config, or the argument of Site::mount):
 *   prefix  a path the whole site lives under, e.g. "/help". Default "" (the site owns "/").
 *   routes  per-surface overrides, relative to the prefix. A string moves it, false leaves it out.
 *           Keys: home, blog, tag, author, docs, search, sitemap, feed, robots, members, events,
 *           stylesheet (the package stylesheet), pages (the /<slug> catch-all for pages), auth (the /auth login, attempt and logout routes).
 *           Setting blog to "" puts the post list at the root and posts at /<slug>; that needs pages off.
 *   show_tags  false hides the tag line on posts. Default true.
 *
 * A path that is null here is not mounted, so nothing may link to it.
 */
final class Urls
{
    private const DEFAULTS = [
        'home' => '', 'blog' => '/blog', 'tag' => '/tag', 'author' => '/author', 'docs' => '/docs',
        'search' => '/search', 'sitemap' => '/sitemap.xml', 'feed' => '/rss.xml', 'robots' => '/robots.txt',
        'members' => '/members/join', 'events' => '/cms/events', 'stylesheet' => '/assets/kipcms.css', 'pages' => '', 'auth' => '',
    ];

    /** @var array<string, string|null> absolute path per key; '' is the root */
    private array $paths = [];
    private readonly string $prefix;
    private readonly bool $showTags;

    /** @param array<string, mixed> $options */
    public function __construct(array $options = [])
    {
        $prefix = $options['prefix'] ?? '';
        if (!is_string($prefix) || ($prefix !== '' && preg_match('#^(?:/[A-Za-z0-9._~-]+)+$#D', $prefix) !== 1)) {
            throw new \InvalidArgumentException('cms prefix must be "" or a path like "/help" without a trailing slash');
        }
        $this->prefix = $prefix;
        $showTags = $options['show_tags'] ?? true;
        if (!is_bool($showTags)) {
            throw new \InvalidArgumentException('cms show_tags must be true or false');
        }
        $this->showTags = $showTags;
        $routes = $options['routes'] ?? [];
        if (!is_array($routes)) {
            throw new \InvalidArgumentException('cms routes must be an array');
        }
        foreach ($routes as $key => $value) {
            if (!array_key_exists((string) $key, self::DEFAULTS)) {
                throw new \InvalidArgumentException("Unknown cms route \"$key\"; known: " . implode(', ', array_keys(self::DEFAULTS)));
            }
            if ($value !== false && !is_string($value)) {
                throw new \InvalidArgumentException("cms route \"$key\" must be a path or false");
            }
            if (is_string($value) && $value !== '' && preg_match('#^(?:/[A-Za-z0-9._~-]+)*/?$#D', $value) !== 1) {
                throw new \InvalidArgumentException("cms route \"$key\" must be a plain path of letters, digits, dots, dashes and slashes: \"$value\"");
            }
        }
        foreach (self::DEFAULTS as $key => $default) {
            $rel = array_key_exists($key, $routes) ? $routes[$key] : $default;
            $this->paths[$key] = $rel === false ? null : $prefix . rtrim((string) $rel, '/');
        }
        if ($this->blogAtRoot() && $this->paths['pages'] !== null) {
            throw new \InvalidArgumentException('cms: blog at the root and the pages catch-all both own /<slug>; set routes.pages to false');
        }
        if ($this->blogAtRoot()) {
            $this->paths['home'] = $prefix;
        }
    }

    /**
     * The urls for a whole app config: reads its `cms` key, so the web app, the CLI and the tick agree.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        $cms = $config['cms'] ?? [];
        return new self(is_array($cms) ? $cms : []);
    }

    /** False hides the tag line on posts (the show_tags option), for a site that has no tag pages and wants no tag text either. */
    public function showTags(): bool
    {
        return $this->showTags;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    /** True when the post list is the site root, so posts sit at /<slug>. */
    public function blogAtRoot(): bool
    {
        return $this->paths['blog'] !== null && $this->paths['blog'] === $this->prefix;
    }

    private function path(string $key): ?string
    {
        $p = $this->paths[$key];
        return $p === null ? null : ($p === '' ? '/' : $p);
    }

    /** The home page (the newest-posts feed), "/" by default. */
    public function home(): ?string
    {
        return $this->path('home');
    }

    public function blog(): ?string
    {
        return $this->path('blog');
    }

    public function post(string $slug): ?string
    {
        return $this->paths['blog'] === null ? null : $this->paths['blog'] . '/' . $slug;
    }

    public function tag(string $tag): ?string
    {
        return $this->paths['tag'] === null ? null : $this->paths['tag'] . '/' . $tag;
    }

    public function author(string $id): ?string
    {
        return $this->paths['author'] === null ? null : $this->paths['author'] . '/' . $id;
    }

    /** The path the author pages hang off ("/author"), or null when not mounted. */
    public function authorRoot(): ?string
    {
        return $this->paths['author'];
    }

    public function docs(): ?string
    {
        return $this->path('docs');
    }

    public function doc(string $section, string $slug): ?string
    {
        return $this->paths['docs'] === null ? null : $this->paths['docs'] . '/' . $section . '/' . $slug;
    }

    public function docsSearch(): ?string
    {
        return $this->paths['docs'] === null ? null : $this->paths['docs'] . '/search';
    }

    public function search(): ?string
    {
        return $this->path('search');
    }

    /** A standalone page by slug, or null when the catch-all is off. */
    public function page(string $slug): ?string
    {
        return $this->paths['pages'] === null ? null : $this->paths['pages'] . '/' . $slug;
    }

    public function sitemap(): ?string
    {
        return $this->path('sitemap');
    }

    public function feed(): ?string
    {
        return $this->path('feed');
    }

    public function robots(): ?string
    {
        return $this->path('robots');
    }

    public function members(): ?string
    {
        return $this->path('members');
    }

    public function membersFromStatic(): ?string
    {
        return $this->paths['members'] === null ? null : $this->paths['members'] . '-from-static';
    }

    public function events(): ?string
    {
        return $this->path('events');
    }

    /** Where the package stylesheet is served, or null when it is switched off. */
    public function stylesheet(): ?string
    {
        return $this->path('stylesheet');
    }

    /** The login, attempt and logout routes. They sit at /auth because the framework redirects there; the prefix does not move them. */
    public function authRoutes(): bool
    {
        return $this->paths['auth'] !== null;
    }

    public function login(): string
    {
        return '/auth/login';
    }

    public function attempt(): string
    {
        return '/auth/attempt';
    }

    public function logout(): string
    {
        return '/auth/logout';
    }

    /**
     * The links of the default layout's nav, only for what is mounted.
     *
     * @return list<array{label: string, href: string}>
     */
    public function nav(): array
    {
        $nav = [];
        foreach ([['Home', $this->home()], ['Blog', $this->blogAtRoot() ? null : $this->blog()], ['Docs', $this->docs()], ['Search', $this->search()]] as [$label, $href]) {
            if ($href !== null) {
                $nav[] = ['label' => $label, 'href' => $href];
            }
        }
        return $nav;
    }

    /**
     * The route pattern for a surface: the path plus a suffix such as "/<slug>" or "/page/<n>".
     * A root path ("/") never doubles its slash.
     */
    public static function join(string $path, string $suffix): string
    {
        return rtrim($path, '/') . $suffix;
    }

    /** SQL for Performance: the public path of an index row, as this map serves it. */
    public function sqlPath(): string
    {
        $whens = [];
        if ($this->paths['blog'] !== null) {
            $whens[] = "WHEN 'post' THEN '" . $this->paths['blog'] . "/' || ci.slug";
        }
        if ($this->paths['pages'] !== null) {
            $whens[] = "WHEN 'page' THEN '" . $this->paths['pages'] . "/' || ci.slug";
        }
        if ($this->paths['docs'] !== null) {
            $whens[] = "WHEN 'docs' THEN '" . $this->paths['docs'] . "/' || ci.docs_section || '/' || ci.slug";
        }
        return $whens === [] ? 'NULL' : 'CASE ci.type ' . implode(' ', $whens) . ' END';
    }
}
