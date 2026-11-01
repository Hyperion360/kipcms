<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

use Kip\App;
use Kip\Cms\Admin\Controllers\DashboardController;

/** Every admin route in one place. Register before the public catch-all page route. */
final class Routes
{
    /** Concrete GET paths, used by tests that sweep every screen. */
    public const GET = ['/admin/cms'];
    /** Concrete POST paths, used by tests that sweep every form target. */
    public const POST = [];

    public static function register(App $app): void
    {
        $app->route('/admin/cms', DashboardController::class, 'index');
    }
}
