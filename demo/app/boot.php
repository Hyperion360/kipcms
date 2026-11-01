<?php
declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\BlogController;
use App\Controllers\DocsController;
use App\Controllers\PageController;
use App\Controllers\SearchController;
use App\Controllers\SeoController;
use Kip\App;
use Kip\Cms\Admin\Routes as AdminRoutes;
use Kip\Cms\ContentDb;
use Kip\Cms\Settings;
use Kip\Session;

/**
 * Builds the app from a config array. Shared by public/index.php, bin/kip and
 * the tests, so all three see the same routes.
 *
 * @param array<string, mixed> $config
 */
return static function (array $config, ?Session $session = null): App {
    $dataDir = (string) ($config['data_dir'] ?? '');
    if ($dataDir !== '' && !is_dir($dataDir)) {
        mkdir($dataDir, 0775, true);
    }
    $pdo = ContentDb::open(substr((string) $config['db']['dsn'], strlen('sqlite:')));
    ContentDb::migrate($pdo);

    $app = new App($config, $session);
    $app->container->instance(Settings::class, new Settings((string) $config['content_dir']));

    // Narrow patterns first, the catch-all page slug last.
    $app->route('/auth/login', AuthController::class, 'login');
    $app->route('/auth/attempt', AuthController::class, 'attempt');
    $app->route('/auth/logout', AuthController::class, 'logout');
    AdminRoutes::register($app);
    $app->route('/', BlogController::class, 'home');
    $app->route('/blog', BlogController::class, 'home');
    $app->route('/blog/<slug>', BlogController::class, 'show');
    $app->route('/tag/<tag>', BlogController::class, 'tag');
    $app->route('/author/<id>', BlogController::class, 'author');
    $app->route('/docs', DocsController::class, 'index');
    $app->route('/docs/search', DocsController::class, 'search');
    $app->route('/docs/<section>/<slug>', DocsController::class, 'show');
    $app->route('/search', SearchController::class, 'index');
    $app->route('/sitemap.xml', SeoController::class, 'sitemap');
    $app->route('/rss.xml', SeoController::class, 'rss');
    $app->route('/robots.txt', SeoController::class, 'robots');
    $app->route('/<slug>', PageController::class, 'show');
    return $app;
};
