<?php
declare(strict_types=1);

namespace Kip\Cms\Site\Controllers;

use Kip\Cms\Analytics;
use Kip\Cms\Settings;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Routing\Post;

/**
 * The analytics intake. A guest endpoint with no ambient authority: the framework's same-origin
 * check refuses cross-site posts, the rate_limit entry for "cms" caps each address, and
 * Analytics::record() validates every field. With the setting off the route does not exist
 * (404), so a site that never opted in has no intake at all.
 */
final class EventsController
{
    public function __construct(
        private readonly Analytics $analytics,
        private readonly Settings $settings,
        private readonly Request $request,
    ) {
    }

    #[Post]
    public function record(): Response
    {
        if (!$this->settings->analytics()) {
            return new Response('Page not found', 404);
        }
        $status = $this->analytics->record($this->request->body);
        $r = (new Response($status === 204 ? '' : 'Rejected', $status))->withHeader('Cache-Control', 'no-store');
        return $status === 429 ? $r->withHeader('Retry-After', (string) (86400 - time() % 86400)) : $r;
    }
}
