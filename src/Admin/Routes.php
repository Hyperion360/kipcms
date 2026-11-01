<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

use Kip\App;
use Kip\Cms\Admin\Controllers\AuthorsController;
use Kip\Cms\Admin\Controllers\DashboardController;
use Kip\Cms\Admin\Controllers\PostsController;

/** Every admin route in one place. Register before the public catch-all page route. */
final class Routes
{
    /** Concrete GET paths, used by tests that sweep every screen. */
    public const GET = [
        '/admin/cms',
        '/admin/cms/posts',
        '/admin/cms/posts/new',
        '/admin/cms/posts/edit/2026-10-27-alpha',
        '/admin/cms/posts/history/2026-10-27-alpha',
        '/admin/cms/authors',
        '/admin/cms/authors/new',
    ];
    /** Concrete POST paths, used by tests that sweep every form target. */
    public const POST = [
        '/admin/cms/posts/create',
        '/admin/cms/posts/save/2026-10-27-alpha',
        '/admin/cms/posts/publish/2026-10-27-alpha',
        '/admin/cms/posts/overwrite/2026-10-27-alpha',
        '/admin/cms/posts/restore/2026-10-27-alpha',
        '/admin/cms/posts/schedule/2026-10-27-alpha',
        '/admin/cms/posts/unpublish/2026-10-27-alpha',
        '/admin/cms/authors/create',
    ];

    public static function register(App $app): void
    {
        $app->route('/admin/cms', DashboardController::class, 'index');
        $app->route('/admin/cms/posts', PostsController::class, 'index');
        $app->route('/admin/cms/posts/new', PostsController::class, 'new');
        $app->route('/admin/cms/posts/create', PostsController::class, 'create');
        $app->route('/admin/cms/posts/edit/<file>', PostsController::class, 'edit');
        $app->route('/admin/cms/posts/save/<file>', PostsController::class, 'save');
        $app->route('/admin/cms/posts/publish/<file>', PostsController::class, 'publish');
        $app->route('/admin/cms/posts/overwrite/<file>', PostsController::class, 'overwrite');
        $app->route('/admin/cms/posts/schedule/<file>', PostsController::class, 'schedule');
        $app->route('/admin/cms/posts/unpublish/<file>', PostsController::class, 'unpublish');
        $app->route('/admin/cms/posts/history/<file>', PostsController::class, 'history');
        $app->route('/admin/cms/posts/restore/<file>', PostsController::class, 'restore');
        $app->route('/admin/cms/authors', AuthorsController::class, 'index');
        $app->route('/admin/cms/authors/new', AuthorsController::class, 'new');
        $app->route('/admin/cms/authors/create', AuthorsController::class, 'create');
    }
}
