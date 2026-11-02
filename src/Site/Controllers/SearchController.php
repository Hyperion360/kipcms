<?php
declare(strict_types=1);

namespace Kip\Cms\Site\Controllers;

use Kip\Cms\Site\Frame;
use Kip\Cms\Site\Head;
use Kip\Cms\Query;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Cms\Site\Templates;

final class SearchController
{
    public function __construct(
        private readonly Query $query,
        private readonly Templates $view,
        private readonly Frame $frame,
        private readonly Head $head,
        private readonly Request $request,
    ) {
    }

    public function index(): Response
    {
        $q = trim($this->request->str('q'));
        // The noindex header also keeps the page cache from storing a row per distinct query.
        return (new Response($this->view->render('search', $this->frame->with('Search', [
            'q' => $q, 'results' => $q === '' ? [] : $this->query->search($q),
        ], $this->head->search('Search')))))->withHeader('X-Robots-Tag', 'noindex');
    }
}
