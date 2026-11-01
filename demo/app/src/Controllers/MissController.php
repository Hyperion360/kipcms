<?php
declare(strict_types=1);

namespace App\Controllers;

use App\NotFound;
use Kip\Http\Response;
use Kip\Routing\Get;

/**
 * Catches deep paths no other route owns, so a redirect stored for an old multi-segment URL
 * still gets its lookup before the 404. Registered after every real route.
 */
final class MissController
{
    public function __construct(private readonly NotFound $notFound)
    {
    }

    #[Get]
    /** The segments are captured by the route and unused: only the request path matters. */
    public function any(string $a, string $b, string $c = '', string $d = ''): Response
    {
        return $this->notFound->respond();
    }
}
