<?php
declare(strict_types=1);

namespace Kip\Cms\Site\Controllers;

use Kip\Cms\Export\Delivery;
use Kip\Cms\Site\Stylesheet;
use Kip\Cms\Site\Urls;
use Kip\Http\Response;

/** Serves the package stylesheet with the same cache rule the static export gives a .css file. */
final class StylesheetController
{
    public function __construct(private readonly Urls $urls)
    {
    }

    public function css(): Response
    {
        $target = ltrim((string) $this->urls->stylesheet(), '/');
        return new Response(Stylesheet::css(), 200, [
            'Content-Type' => Delivery::contentType($target),
            'Cache-Control' => Delivery::cacheControl($target),
        ]);
    }
}
