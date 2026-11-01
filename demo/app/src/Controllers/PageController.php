<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Frame;
use App\Head;
use App\NotFound;
use Kip\Cms\Query;
use Kip\Http\Response;
use Kip\View;

final class PageController
{
    public function __construct(
        private readonly Query $query,
        private readonly View $view,
        private readonly Frame $frame,
        private readonly Head $head,
    ) {
    }

    public function show(string $slug): Response
    {
        $page = $this->query->page($slug);
        if ($page === null) {
            return NotFound::response($this->view, $this->frame);
        }
        return new Response($this->view->render('pages/show', $this->frame->with((string) $page['title'], ['page' => $page], $this->head->page($page))));
    }
}
