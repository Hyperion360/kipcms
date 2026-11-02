<?php
declare(strict_types=1);

namespace Kip\Cms\Tests\Support;

use Kip\Http\Response;

/** A page that belongs to the host app in the mount tests, not to KipCMS. */
final class HostHome
{
    public function index(): Response
    {
        return new Response('host home');
    }
}
