<?php
declare(strict_types=1);

namespace Kip\Cms\Site\Controllers;

use Kip\Cms\Site\Frame;
use Kip\Cms\Site\Head;
use Kip\Cms\Site\NotFound;
use Kip\Cms\DocsNav;
use Kip\Cms\DocsToc;
use Kip\Cms\Query;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Cms\Site\Templates;
use Kip\Cms\Site\Urls;

final class DocsController
{
    public function __construct(
        private readonly Query $query,
        private readonly Templates $view,
        private readonly Frame $frame,
        private readonly Head $head,
        private readonly NotFound $notFound,
        private readonly Request $request,
        private readonly Urls $urls,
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
            return $this->notFound->respond();
        }
        $meta = json_decode((string) ($row['meta'] ?? ''), true);
        $docs = is_array($meta) && is_array($meta['docs'] ?? null) ? $meta['docs'] : [];
        $built = DocsToc::build((string) $row['html'], $docs['toc'] ?? null);
        $row['html'] = $built['html'];
        return new Response($this->view->render('docs/show', $this->frame->with((string) $row['title'], [
            'doc' => $row,
            'toc' => count($built['toc']) >= 2 ? $built['toc'] : [],
            'sections' => DocsNav::sections($row['sidebar']),
            'near' => DocsNav::neighbors($row['sidebar'], $section, $slug, $docs, $this->urls),
            'current' => [$section, $slug],
        ], $this->head->docs($row))));
    }

    public function search(): Response
    {
        $q = trim($this->request->str('q'));
        // The noindex header also keeps the page cache from storing a row per distinct query.
        return (new Response($this->view->render('docs/search', $this->frame->with('Search Docs', [
            'q' => $q, 'results' => $q === '' ? [] : $this->query->search($q, 'docs'),
        ], $this->head->search('Search Docs')))))->withHeader('X-Robots-Tag', 'noindex');
    }
}
