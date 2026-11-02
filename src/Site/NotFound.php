<?php
declare(strict_types=1);

namespace Kip\Cms\Site;

use Kip\Cms\Redirects;
use Kip\Http\Request;
use Kip\Http\Response;

/**
 * The one place a missing page ends. A path with a stored redirect answers 301 (or the stored
 * status) to the new path; anything else gets the site's 404 page. Live pages never get here,
 * so they never pay for the redirect lookup.
 */
final class NotFound
{
    public function __construct(
        private readonly Templates $view,
        private readonly Frame $frame,
        private readonly Request $request,
        private readonly Redirects $redirects,
    ) {
    }

    public function respond(): Response
    {
        if (in_array($this->request->method, ['GET', 'HEAD'], true)) {
            $hit = $this->redirects->lookup($this->request->path);
            if ($hit !== null) {
                return Response::redirect($hit['to'], $hit['status']);
            }
        }
        return new Response($this->view->render('404', $this->frame->with('Not Found')), 404);
    }
}
