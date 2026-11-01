<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Frame;
use App\Head;
use App\NotFound;
use Kip\Cms\DocsNav;
use Kip\Cms\Query;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\View;

final class DocsController
{
    public function __construct(
        private readonly Query $query,
        private readonly View $view,
        private readonly Frame $frame,
        private readonly Head $head,
        private readonly Request $request,
    ) {
    }

    public function index(): Response
    {
        $sections = DocsNav::sections($this->query->docsSidebar());
        return new Response($this->view->render('docs/index', $this->frame->with('Docs', ['sections' => $sections], $this->head->docsIndex())));
    }

    public function show(string $section, string $slug): Response
    {
        $row = $this->query->docsPage($section, $slug);
        if ($row === null) {
            return NotFound::response($this->view, $this->frame);
        }
        return new Response($this->view->render('docs/show', $this->frame->with((string) $row['title'], [
            'doc' => $row,
            'sections' => DocsNav::sections($row['sidebar']),
            'near' => DocsNav::neighbors($row['sidebar'], $section, $slug),
            'current' => [$section, $slug],
        ], $this->head->docs($row))));
    }

    public function search(): Response
    {
        $q = trim($this->request->str('q'));
        return new Response($this->view->render('docs/search', $this->frame->with('Search Docs', [
            'q' => $q, 'results' => $q === '' ? [] : $this->query->search($q, 'docs'),
        ], $this->head->search('Search Docs'))));
    }
}
