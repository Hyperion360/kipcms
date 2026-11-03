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
        foreach (self::table() as [$pattern, $controller, $action]) {
            $app->route($pattern, $controller, $action);
        }
    }

    /**
     * @return list<array{string, class-string, string}> pattern, controller, action
     */
    public static function table(): array
    {
        $t = [];
        $t[] = ['/admin/cms', DashboardController::class, 'index'];
        $t[] = ['/admin/cms/posts', PostsController::class, 'index'];
        $t[] = ['/admin/cms/posts/new', PostsController::class, 'new'];
        $t[] = ['/admin/cms/posts/create', PostsController::class, 'create'];
        $t[] = ['/admin/cms/posts/edit/<file>', PostsController::class, 'edit'];
        $t[] = ['/admin/cms/posts/save/<file>', PostsController::class, 'save'];
        $t[] = ['/admin/cms/posts/publish/<file>', PostsController::class, 'publish'];
        $t[] = ['/admin/cms/posts/overwrite/<file>', PostsController::class, 'overwrite'];
        $t[] = ['/admin/cms/posts/schedule/<file>', PostsController::class, 'schedule'];
        $t[] = ['/admin/cms/posts/unpublish/<file>', PostsController::class, 'unpublish'];
        $t[] = ['/admin/cms/posts/history/<file>', PostsController::class, 'history'];
        $t[] = ['/admin/cms/posts/restore/<file>', PostsController::class, 'restore'];
        $t[] = ['/admin/cms/authors', AuthorsController::class, 'index'];
        $t[] = ['/admin/cms/authors/new', AuthorsController::class, 'new'];
        $t[] = ['/admin/cms/authors/create', AuthorsController::class, 'create'];
        $t[] = ['/admin/cms/authors/edit/<id>', AuthorsController::class, 'edit'];
        $t[] = ['/admin/cms/authors/update/<id>', AuthorsController::class, 'update'];
        $t[] = ['/admin/cms/authors/delete/<id>', AuthorsController::class, 'delete'];
        $t[] = ['/admin/cms/content', ContentController::class, 'index'];
        $t[] = ['/admin/cms/content/new', ContentController::class, 'new'];
        $t[] = ['/admin/cms/content/create', ContentController::class, 'create'];
        foreach (['edit', 'save', 'publish', 'schedule', 'overwrite', 'unpublish', 'history', 'restore'] as $action) {
            $t[] = ["/admin/cms/content/$action/<dir>/<file>", ContentController::class, $action];
        }
        $t[] = ['/admin/cms/settings', SettingsController::class, 'index'];
        $t[] = ['/admin/cms/settings/save', SettingsController::class, 'save'];
        $t[] = ['/admin/cms/media', MediaController::class, 'index'];
        $t[] = ['/admin/cms/media/upload', MediaController::class, 'upload'];
        $t[] = ['/admin/cms/media/alt', MediaController::class, 'alt'];
        $t[] = ['/admin/cms/members', MembersController::class, 'index'];
        $t[] = ['/admin/cms/members/export', MembersController::class, 'export'];
        $t[] = ['/admin/cms/performance', PerformanceController::class, 'index'];
        return $t;
    }
}
