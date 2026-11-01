<?php
declare(strict_types=1);

namespace App;

use Kip\Http\Response;
use Kip\View;

final class NotFound
{
    public static function response(View $view, Frame $frame): Response
    {
        return new Response($view->render('404', $frame->with('Not Found')), 404);
    }
}
