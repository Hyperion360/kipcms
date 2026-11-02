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
use Kip\Cms\Validator;

/**
 * Mounts KipCMS on a Kip app: the services, the admin, and the public site. One call, after
 * `new App($config)`.
 */
final class Site
{
    /**
     * @param array<string, mixed> $options
     */
    public static function mount(App $app, array $options = []): void
    {
        $config = self::config($app);
        $dataDir = (string) ($config['data_dir'] ?? '');
        if ($dataDir !== '' && !is_dir($dataDir)) {
            mkdir($dataDir, 0775, true);
        }
        $pdo = ContentDb::open(substr((string) $config['db']['dsn'], strlen('sqlite:')));
        ContentDb::migrate($pdo);

        $content = (string) $config['content_dir'];
        $settings = new Settings($content);
        $app->container->instance(Settings::class, $settings);
        $app->container->instance(Templates::class, new Templates((string) ($options['views'] ?? '')));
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
        $app->container->instance(Performance::class, new Performance($pdo));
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
        $app->notFound(static fn(\Kip\Http\Request $r): \Kip\Http\Response => $redirects->response($r) ?? $miss->respond($r));
        $app->container->instance(Saver::class, new Saver($pdo, new Indexer($pdo, $content), $purger, $revisions, $settings, $content));

        // Narrow patterns first, the catch-all page slug last.
        $app->route('/auth/login', AuthController::class, 'login');
        $app->route('/auth/attempt', AuthController::class, 'attempt');
        $app->route('/auth/logout', AuthController::class, 'logout');
        AdminRoutes::register($app);
        // Unknown admin addresses answer every routed verb like a real one does to a stranger (see Admin\Gate).
        $app->route('/admin', MissController::class, 'bare');
        $app->route('/cms/events', EventsController::class, 'record');
        $app->route('/members/join', MembersController::class, 'join');
        if (($config['members_cross_site'] ?? false) === true) {
            $app->route('/members/join-from-static', MembersController::class, 'joinFromStatic');
        }
        $app->route('/', BlogController::class, 'home');
        $app->route('/page/<n>', BlogController::class, 'homePage');
        $app->route('/blog', BlogController::class, 'blog');
        $app->route('/blog/<slug>', BlogController::class, 'show');
        $app->route('/blog/page/<n>', BlogController::class, 'blogPage');
        $app->route('/tag/<tag>', BlogController::class, 'tag');
        $app->route('/tag/<tag>/page/<n>', BlogController::class, 'tagPage');
        $app->route('/author/<id>', BlogController::class, 'author');
        $app->route('/author/<id>/page/<n>', BlogController::class, 'authorPage');
        $app->route('/docs', DocsController::class, 'index');
        $app->route('/docs/search', DocsController::class, 'search');
        $app->route('/docs/<section>/<slug>', DocsController::class, 'show');
        $app->route('/search', SearchController::class, 'index');
        $app->route('/sitemap.xml', SeoController::class, 'sitemap');
        $app->route('/rss.xml', SeoController::class, 'rss');
        $app->route('/robots.txt', SeoController::class, 'robots');
        $app->route('/<slug>', PageController::class, 'show');
        // Deeper paths nothing else owns: only here so a stored redirect gets its lookup before the 404.
        $app->route('/<a>/<b>', MissController::class, 'any');
        $app->route('/<a>/<b>/<c>', MissController::class, 'any');
        $app->route('/<a>/<b>/<c>/<d>', MissController::class, 'any');
    }

    /** @return array<string, mixed> */
    private static function config(App $app): array
    {
        $keys = ['data_dir', 'db', 'content_dir', 'media_dir', 'media_mover', 'media_max_bytes', 'caps', 'members_cross_site', 'cache_db'];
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
