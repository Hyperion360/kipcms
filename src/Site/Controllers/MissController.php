<?php
declare(strict_types=1);

namespace Kip\Cms\Site\Controllers;

use Kip\Cms\Site\NotFound;
use Kip\Http\Response;
use Kip\Routing\Delete;
use Kip\Routing\Get;
use Kip\Routing\Post;
use Kip\Routing\Put;

/**
 * Catches deep paths no other route owns, so a redirect stored for an old multi-segment URL
 * still gets its lookup before the 404. Registered after every real route. It takes every routed verb so
 * an unknown address under /admin answers a stranger with the same 404 a real admin address does, not a 405.
 */
final class MissController
{
    public function __construct(private readonly NotFound $notFound)
    {
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    /** The segments are captured by the route and unused: only the request path matters. */
    public function any(string $a, string $b, string $c = '', string $d = ''): Response
    {
        return $this->notFound->respond();
    }

    /** The bare /admin address: nothing lives there, and it must read like every other admin miss. */
    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function bare(): Response
    {
        return $this->notFound->respond();
    }
}
