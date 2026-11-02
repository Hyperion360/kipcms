<?php
declare(strict_types=1);

namespace Kip\Cms\Site\Controllers;

use Kip\Cms\Site\Frame;
use Kip\Cms\Site\Head;
use Kip\Cms\Site\NotFound;
use Kip\Cms\Query;
use Kip\Http\Response;
use Kip\Cms\Site\Templates;

final class PageController
{
    public function __construct(
        private readonly Query $query,
        private readonly Templates $view,
        private readonly Frame $frame,
        private readonly Head $head,
        private readonly NotFound $notFound,
    ) {
    }

    public function show(string $slug): Response
    {
        $page = $this->query->page($slug);
        if ($page === null) {
            return $this->notFound->respond();
        }
        return new Response($this->view->render('pages/show', $this->frame->with((string) $page['title'], ['page' => $page], $this->head->page($page))));
    }
}
