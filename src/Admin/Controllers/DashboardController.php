<?php
declare(strict_types=1);

namespace Kip\Cms\Admin\Controllers;

use Kip\Cms\Admin\Gate;
use Kip\Cms\Admin\Screen;
use Kip\Http\Response;
use Kip\Routing\Get;
use Kip\Routing\Post;

final class DashboardController
{
    public function __construct(private readonly Gate $gate, private readonly Screen $screen)
    {
    }

    #[Get]
    #[Post]
    public function index(): Response
    {
        return $this->gate->guard() ?? $this->screen->render('dashboard', 'Dashboard', ['nav' => 'dashboard']);
    }
}
