<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

use Kip\Http\Request;
use Kip\Http\Response;

/**
 * What a stranger sees at an admin address. The Gate answers with this, and the site hands it the same
 * renderer it uses for every unknown path, so a real admin address and an unknown one look identical.
 * Without a renderer set it is the framework's plain 404.
 */
final class MissPage
{
    private ?\Closure $render = null;

    /** @param \Closure(Request): Response $render */
    public function renderWith(\Closure $render): void
    {
        $this->render = $render;
    }

    public function respond(Request $request): Response
    {
        return $this->render !== null ? ($this->render)($request) : new Response('Page not found', 404);
    }
}
