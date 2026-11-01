<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

use Kip\App;
use Kip\Cms\Admin\Controllers\AuthorsController;
use Kip\Cms\Admin\Controllers\ContentController;
use Kip\Cms\Admin\Controllers\DashboardController;
use Kip\Cms\Admin\Controllers\MediaController;
use Kip\Cms\Admin\Controllers\MembersController;
use Kip\Cms\Admin\Controllers\PerformanceController;
use Kip\Cms\Admin\Controllers\PostsController;
use Kip\Cms\Admin\Controllers\SettingsController;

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
        '/admin/cms/authors/edit/jane-doe',
        '/admin/cms/content',
        '/admin/cms/content/new',
        '/admin/cms/content/edit/pages/about',
        '/admin/cms/content/history/pages/about',
        '/admin/cms/settings',
        '/admin/cms/media',
        '/admin/cms/members',
        '/admin/cms/members/export',
        '/admin/cms/performance',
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
        '/admin/cms/authors/update/jane-doe',
        '/admin/cms/authors/delete/jane-doe',
        '/admin/cms/content/create',
        '/admin/cms/content/save/pages/about',
        '/admin/cms/content/publish/pages/about',
        '/admin/cms/content/schedule/pages/about',
        '/admin/cms/content/overwrite/pages/about',
        '/admin/cms/content/unpublish/pages/about',
        '/admin/cms/content/restore/pages/about',
        '/admin/cms/settings/save',
        '/admin/cms/media/upload',
        '/admin/cms/media/alt',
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
        $app->route('/admin/cms/authors/edit/<id>', AuthorsController::class, 'edit');
        $app->route('/admin/cms/authors/update/<id>', AuthorsController::class, 'update');
        $app->route('/admin/cms/authors/delete/<id>', AuthorsController::class, 'delete');
        $app->route('/admin/cms/content', ContentController::class, 'index');
        $app->route('/admin/cms/content/new', ContentController::class, 'new');
        $app->route('/admin/cms/content/create', ContentController::class, 'create');
        foreach (['edit', 'save', 'publish', 'schedule', 'overwrite', 'unpublish', 'history', 'restore'] as $action) {
            $app->route("/admin/cms/content/$action/<dir>/<file>", ContentController::class, $action);
        }
        $app->route('/admin/cms/settings', SettingsController::class, 'index');
        $app->route('/admin/cms/settings/save', SettingsController::class, 'save');
        $app->route('/admin/cms/media', MediaController::class, 'index');
        $app->route('/admin/cms/media/upload', MediaController::class, 'upload');
        $app->route('/admin/cms/media/alt', MediaController::class, 'alt');
        $app->route('/admin/cms/members', MembersController::class, 'index');
        $app->route('/admin/cms/members/export', MembersController::class, 'export');
        $app->route('/admin/cms/performance', PerformanceController::class, 'index');
    }
}
