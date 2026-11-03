<?php
declare(strict_types=1);

namespace Kip\Cms\Site;

use Kip\App;
use Kip\Cms\Admin\MissPage;
use Kip\Cms\Admin\Routes as AdminRoutes;
use Kip\Cms\Admin\Saver;
use Kip\Cms\Analytics;
use Kip\Cms\CachePurger;
use Kip\Cms\ContentDb;
use Kip\Cms\Indexer;
use Kip\Cms\Media;
use Kip\Cms\Members;
use Kip\Cms\Performance;
use Kip\Cms\Redirects;
use Kip\Cms\Revisions;
use Kip\Cms\Locks;
use Kip\Cms\Settings;
use Kip\Cms\Site\Controllers\AuthController;
use Kip\Cms\Site\Controllers\BlogController;
use Kip\Cms\Site\Controllers\DocsController;
use Kip\Cms\Site\Controllers\EventsController;
use Kip\Cms\Site\Controllers\MembersController;
use Kip\Cms\Site\Controllers\MissController;
use Kip\Cms\Site\Controllers\PageController;
use Kip\Cms\Site\Controllers\SearchController;
use Kip\Cms\Site\Controllers\SeoController;
use Kip\Cms\Site\Controllers\StylesheetController;
use Kip\Cms\Validator;

/**
 * Mounts KipCMS on a Kip app: the services, the admin, and the public site. One call, after
 * `new App($config)`.
 */
final class Site
{
    /**
     * The whole front controller in one call: prepares the folders, builds the app with a
     * persistent lazy session, and mounts the site. Use it when the app is only the CMS; a host
     * that builds its own App calls prepare() before `new App` and mount() after.
     *
     * @param array<string, mixed> $config the app config
     * @param array<string, mixed> $options the same options as mount()
     */
    public static function boot(array $config, \Kip\Http\Request $request, array $options = []): App
    {
        self::prepare($config);
        $app = new App($config, Sessions::lazy($config, $request->secure));
        self::mount($app, $options);
        return $app;
    }

    /**
     * Creates what the app needs on disk before `new App($config)` opens its databases: `data_dir`
     * and the folder of each SQLite file named by `db`, `cache_db` and `log_db`. It does nothing
     * for folders that exist, so it is safe on every request.
     *
     * @param array<string, mixed> $config the app config
     */
    public static function prepare(array $config): void
    {
        $dirs = [(string) ($config['data_dir'] ?? '')];
        foreach (['db', 'cache_db', 'log_db'] as $key) {
            $dsn = is_array($config[$key] ?? null) ? (string) ($config[$key]['dsn'] ?? '') : '';
            if (str_starts_with($dsn, 'sqlite:') && !str_starts_with($dsn, 'sqlite::memory:') && $dsn !== 'sqlite:') {
                $dirs[] = dirname(substr($dsn, strlen('sqlite:')));
            }
        }
        foreach ($dirs as $dir) {
            if ($dir !== '' && !is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create the folder $dir; make its parent writable.");
            }
        }
    }

    /**
     * @param array<string, mixed> $options prefix, routes (see Urls), views (override template directory), admin (callable(Session): ?string that names the signed-in admin from the host's own session, see AdminCheck; false registers no admin and no sign-in routes at all), show_tags (false hides the tag line on posts), layout (callable(array $page): string that wraps every content page, see Templates::page), not_found (false leaves the app's own notFound handler alone)
     */
    public static function mount(App $app, array $options = []): void
    {
        $config = self::config($app);
        $cms = $app->config('cms');
        $options += is_array($cms) ? $cms : [];
        $urls = new Urls($options);
        $admin = $options['admin'] ?? null;
        $adminOff = $admin === false;
        if ($adminOff) {
            $admin = null;
        }
        if ($admin !== null && !is_callable($admin)) {
            throw new \InvalidArgumentException('The admin option must be a callable taking the Session and returning the admin email or null, or false to leave the admin out.');
        }
        $app->container->instance(\Kip\Cms\Admin\AdminCheck::class, new \Kip\Cms\Admin\AdminCheck($admin === null ? null : \Closure::fromCallable($admin)));
        $layout = $options['layout'] ?? null;
        if ($layout !== null && !is_callable($layout)) {
            throw new \InvalidArgumentException('The layout option must be a callable taking the page array and returning the document.');
        }
        $app->container->instance(Urls::class, $urls);
        self::prepare($config);
        $dataDir = (string) ($config['data_dir'] ?? '');
        $pdo = ContentDb::open(substr((string) $config['db']['dsn'], strlen('sqlite:')));
        ContentDb::migrate($pdo);

        $content = (string) $config['content_dir'];
        $settings = Settings::fromConfig($config);
        $app->container->instance(Settings::class, $settings);
        $app->container->instance(Templates::class, new Templates((string) ($options['views'] ?? ''), $layout));
        // Admin writes go through a raw PDO, so the framework's write tap never fires: the Saver purges explicitly.
        $revisions = new Revisions($pdo);
        $app->container->instance(Revisions::class, $revisions);
        $app->container->instance(Validator::class, new Validator($pdo));
        $purger = CachePurger::fromConfig($config);
        $app->container->instance(CachePurger::class, $purger);
        $app->container->instance(\PDO::class, $pdo);
        $mover = $config['media_mover'] ?? null;
        $app->container->instance(Media::class, new Media(
            $pdo,
            (string) ($config['media_dir'] ?? $dataDir . '/media'),
            (int) ($config['media_max_bytes'] ?? \Kip\Storage::DEFAULT_MAX_BYTES),
            null,
            $mover instanceof \Closure ? $mover : null,
        ));
        // Global caps on new guest rows per UTC day (config 'caps'; 0 turns one off). The per-address rate limit
        // cannot stop many addresses, so these bound the table sizes.
        $caps = is_array($config['caps'] ?? null) ? $config['caps'] : [];
        $app->container->instance(Analytics::class, new Analytics($pdo, null, (int) ($caps['events_per_day'] ?? Analytics::DEFAULT_DAILY_CAP)));
        $app->container->instance(Members::class, new Members($pdo, null, (int) ($caps['members_per_day'] ?? Members::DEFAULT_DAILY_CAP)));
        $app->container->instance(Performance::class, new Performance($pdo, $urls));
        $redirects = new Redirects($pdo, $purger);
        $app->container->instance(Redirects::class, $redirects);
        // Paths the router never matches (/old.html, /About) get their redirect lookup here; a miss stays the plain 404.
        // Everything that misses, including a stranger at a real admin address, ends in the one styled 404.
        $miss = new MissPage();
        $miss->renderWith(static function (\Kip\Http\Request $r) use ($app): \Kip\Http\Response {
            $scope = clone $app->container;
            $scope->instance(\Kip\Http\Request::class, $r);
            return $scope->make(NotFound::class)->respond();
        });
        $app->container->instance(MissPage::class, $miss);
        if (($options['not_found'] ?? true) !== false) {
            $app->notFound(static fn(\Kip\Http\Request $r): \Kip\Http\Response => $redirects->response($r) ?? $miss->respond($r));
        }
        $app->container->instance(Saver::class, new Saver($pdo, new Indexer($pdo, $content, null, null, $urls), $purger, $revisions, $settings, $content, null, $urls, Locks::runtimeDir($config)));

        foreach (self::table($urls, !$adminOff, ($config['members_cross_site'] ?? false) === true) as [$pattern, $controller, $action]) {
            $app->route($pattern, $controller, $action);
        }
    }

    /**
     * Every route a mount registers, as "VERB /path" in registration order (the first match wins, so
     * the order is part of the answer). Parameters keep their names: `GET /blog/<slug>`. It reads the
     * same options as mount(), including the `cms` key of $config, and is built from the same table
     * mount() registers, so a host can assert its route inventory without booting an app:
     *
     *     $routes = Site::routes(['prefix' => '/help', 'admin' => false], $config);
     *
     * @param array<string, mixed> $options the same options as mount()
     * @param array<string, mixed> $config the app config; only `cms` and `members_cross_site` are read
     * @return list<string>
     */
    public static function routes(array $options = [], array $config = []): array
    {
        $cms = $config['cms'] ?? null;
        $options += is_array($cms) ? $cms : [];
        $out = [];
        foreach (self::table(new Urls($options), ($options['admin'] ?? null) !== false, ($config['members_cross_site'] ?? false) === true) as [$pattern, $controller, $action]) {
            $verbs = [];
            foreach ((new \ReflectionMethod($controller, $action))->getAttributes() as $attr) {
                $verb = strtoupper(substr(strrchr('\\' . $attr->getName(), '\\'), 1));
                if (in_array($verb, ['GET', 'POST', 'PUT', 'DELETE'], true)) {
                    $verbs[] = $verb;
                }
            }
            foreach ($verbs === [] ? ['GET'] : $verbs as $verb) {
                $out[] = $verb . ' ' . $pattern;
            }
        }
        return $out;
    }

    /**
     * The one list of routes: narrow patterns first, the catch-alls last.
     *
     * @return list<array{string, class-string, string}> pattern, controller, action
     */
    private static function table(Urls $urls, bool $admin, bool $membersCrossSite): array
    {
        $t = [];
        if ($admin) {
            if ($urls->authRoutes()) {
                $t[] = [$urls->login(), AuthController::class, 'login'];
                $t[] = [$urls->attempt(), AuthController::class, 'attempt'];
                $t[] = [$urls->logout(), AuthController::class, 'logout'];
            }
            foreach (AdminRoutes::table() as $r) {
                $t[] = $r;
            }
            // Unknown admin addresses answer every routed verb like a real one does to a stranger (see Admin\Gate).
            $t[] = ['/admin', MissController::class, 'bare'];
        }
        if ($urls->stylesheet() !== null) {
            $t[] = [$urls->stylesheet(), StylesheetController::class, 'css'];
        }
        if ($urls->events() !== null) {
            $t[] = [$urls->events(), EventsController::class, 'record'];
        }
        if ($urls->members() !== null) {
            $t[] = [$urls->members(), MembersController::class, 'join'];
            if ($membersCrossSite) {
                $t[] = [(string) $urls->membersFromStatic(), MembersController::class, 'joinFromStatic'];
            }
        }
        if ($urls->home() !== null) {
            $t[] = [$urls->home(), BlogController::class, 'home'];
            $t[] = [Urls::join($urls->home(), '/page/<n>'), BlogController::class, 'homePage'];
        }
        if ($urls->blog() !== null && !$urls->blogAtRoot()) {
            $t[] = [$urls->blog(), BlogController::class, 'blog'];
            $t[] = [(string) $urls->post('<slug>'), BlogController::class, 'show'];
            $t[] = [Urls::join($urls->blog(), '/page/<n>'), BlogController::class, 'blogPage'];
        }
        if ($urls->tag('<tag>') !== null) {
            $t[] = [(string) $urls->tag('<tag>'), BlogController::class, 'tag'];
            $t[] = [Urls::join((string) $urls->tag('<tag>'), '/page/<n>'), BlogController::class, 'tagPage'];
        }
        if ($urls->author('<id>') !== null) {
            $t[] = [(string) $urls->author('<id>'), BlogController::class, 'author'];
            $t[] = [Urls::join((string) $urls->author('<id>'), '/page/<n>'), BlogController::class, 'authorPage'];
        }
        if ($urls->docs() !== null) {
            $t[] = [$urls->docs(), DocsController::class, 'index'];
            $t[] = [(string) $urls->docsSearch(), DocsController::class, 'search'];
            $t[] = [(string) $urls->doc('<section>', '<slug>'), DocsController::class, 'show'];
        }
        if ($urls->search() !== null) {
            $t[] = [$urls->search(), SearchController::class, 'index'];
        }
        if ($urls->sitemap() !== null) {
            $t[] = [$urls->sitemap(), SeoController::class, 'sitemap'];
        }
        if ($urls->feed() !== null) {
            $t[] = [$urls->feed(), SeoController::class, 'rss'];
        }
        if ($urls->robots() !== null) {
            $t[] = [$urls->robots(), SeoController::class, 'robots'];
        }
        if ($urls->blogAtRoot()) {
            $t[] = [(string) $urls->post('<slug>'), BlogController::class, 'show'];
        }
        if ($urls->page('<slug>') !== null) {
            $t[] = [$urls->page('<slug>'), PageController::class, 'show'];
            // Deeper paths nothing else owns: only here so a stored redirect gets its lookup before the 404.
            // They exist only when this site owns the whole prefix; a host that keeps its own pages does
            // its own redirect lookup (see Redirects::response).
            $t[] = [$urls->prefix() . '/<a>/<b>', MissController::class, 'any'];
            $t[] = [$urls->prefix() . '/<a>/<b>/<c>', MissController::class, 'any'];
            $t[] = [$urls->prefix() . '/<a>/<b>/<c>/<d>', MissController::class, 'any'];
        }
        return $t;
    }

    /** @return array<string, mixed> */
    private static function config(App $app): array
    {
        $keys = ['data_dir', 'db', 'content_dir', 'media_dir', 'media_mover', 'media_max_bytes', 'caps', 'members_cross_site', 'cache_db', 'cms', 'runtime_dir'];
        $config = [];
        foreach ($keys as $k) {
            $v = $app->config($k);
            if ($v !== null) {
                $config[$k] = $v;
            }
        }
        return $config;
    }
}
