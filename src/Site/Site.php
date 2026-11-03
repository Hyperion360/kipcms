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

        // Narrow patterns first, the catch-alls last.
        if ($urls->authRoutes() && !$adminOff) {
            $app->route($urls->login(), AuthController::class, 'login');
            $app->route($urls->attempt(), AuthController::class, 'attempt');
            $app->route($urls->logout(), AuthController::class, 'logout');
        }
        if (!$adminOff) {
            AdminRoutes::register($app);
            // Unknown admin addresses answer every routed verb like a real one does to a stranger (see Admin\Gate).
            $app->route('/admin', MissController::class, 'bare');
        }
        if ($urls->stylesheet() !== null) {
            $app->route($urls->stylesheet(), StylesheetController::class, 'css');
        }
        if ($urls->events() !== null) {
            $app->route($urls->events(), EventsController::class, 'record');
        }
        if ($urls->members() !== null) {
            $app->route($urls->members(), MembersController::class, 'join');
            if (($config['members_cross_site'] ?? false) === true) {
                $app->route((string) $urls->membersFromStatic(), MembersController::class, 'joinFromStatic');
            }
        }
        if ($urls->home() !== null) {
            $app->route($urls->home(), BlogController::class, 'home');
            $app->route(Urls::join($urls->home(), '/page/<n>'), BlogController::class, 'homePage');
        }
        if ($urls->blog() !== null && !$urls->blogAtRoot()) {
            $app->route($urls->blog(), BlogController::class, 'blog');
            $app->route((string) $urls->post('<slug>'), BlogController::class, 'show');
            $app->route(Urls::join($urls->blog(), '/page/<n>'), BlogController::class, 'blogPage');
        }
        if ($urls->tag('<tag>') !== null) {
            $app->route((string) $urls->tag('<tag>'), BlogController::class, 'tag');
            $app->route(Urls::join((string) $urls->tag('<tag>'), '/page/<n>'), BlogController::class, 'tagPage');
        }
        if ($urls->author('<id>') !== null) {
            $app->route((string) $urls->author('<id>'), BlogController::class, 'author');
            $app->route(Urls::join((string) $urls->author('<id>'), '/page/<n>'), BlogController::class, 'authorPage');
        }
        if ($urls->docs() !== null) {
            $app->route($urls->docs(), DocsController::class, 'index');
            $app->route((string) $urls->docsSearch(), DocsController::class, 'search');
            $app->route((string) $urls->doc('<section>', '<slug>'), DocsController::class, 'show');
        }
        if ($urls->search() !== null) {
            $app->route($urls->search(), SearchController::class, 'index');
        }
        if ($urls->sitemap() !== null) {
            $app->route($urls->sitemap(), SeoController::class, 'sitemap');
        }
        if ($urls->feed() !== null) {
            $app->route($urls->feed(), SeoController::class, 'rss');
        }
        if ($urls->robots() !== null) {
            $app->route($urls->robots(), SeoController::class, 'robots');
        }
        if ($urls->blogAtRoot()) {
            $app->route((string) $urls->post('<slug>'), BlogController::class, 'show');
        }
        if ($urls->page('<slug>') !== null) {
            $app->route($urls->page('<slug>'), PageController::class, 'show');
            // Deeper paths nothing else owns: only here so a stored redirect gets its lookup before the 404.
            // They exist only when this site owns the whole prefix; a host that keeps its own pages does
            // its own redirect lookup (see Redirects::response).
            $app->route($urls->prefix() . '/<a>/<b>', MissController::class, 'any');
            $app->route($urls->prefix() . '/<a>/<b>/<c>', MissController::class, 'any');
            $app->route($urls->prefix() . '/<a>/<b>/<c>/<d>', MissController::class, 'any');
        }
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
