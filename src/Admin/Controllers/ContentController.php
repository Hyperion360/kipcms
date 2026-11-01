<?php
declare(strict_types=1);

namespace Kip\Cms\Admin\Controllers;

use Kip\Cms\Admin\EditFlow;
use Kip\Cms\Admin\EditTarget;
use Kip\Cms\Admin\Gate;
use Kip\Cms\Admin\Saver;
use Kip\Cms\Admin\Screen;
use Kip\Cms\Document;
use Kip\Cms\Validator;
use Kip\Database;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Routing\Delete;
use Kip\Routing\Get;
use Kip\Routing\Post;
use Kip\Routing\Put;

/**
 * Pages and docs pages. The list and the create form live here; editing is the same EditFlow
 * posts use, so both kinds get the same gate, locking, history and scheduling.
 *
 * Routes carry `<dir>/<file>`: `pages` for pages/<file>.md, otherwise the docs section for
 * docs/<dir>/<file>.md. A docs section therefore cannot be called `pages`.
 */
final class ContentController
{
    private const PER_PAGE = 30;
    private const SECTION = Validator::SEGMENT_RE;

    public function __construct(
        private readonly Gate $gate,
        private readonly Screen $screen,
        private readonly Request $request,
        private readonly Database $db,
        private readonly Saver $saver,
        private readonly EditFlow $flow,
    ) {
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function index(): Response
    {
        if ($deny = $this->gate->guard()) {
            return $deny;
        }
        $type = $this->request->str('type');
        $type = in_array($type, ['page', 'docs'], true) ? $type : '';
        $page = max(1, (int) $this->request->str('page'));
        $where = "type IN ('page', 'docs') AND (path LIKE 'pages/%' OR path LIKE 'docs/%/%')" . ($type !== '' ? ' AND type = ?' : '');
        $rows = $this->db->all(
            "SELECT path, title, type, status, slug, docs_section, published_at FROM content_index WHERE $where
             ORDER BY type, docs_section, docs_order, path LIMIT " . (self::PER_PAGE + 1) . ' OFFSET ' . (($page - 1) * self::PER_PAGE),
            $type !== '' ? [$type] : [],
        );
        return $this->screen->render('content/index', 'Pages and docs', [
            'nav' => 'content',
            'rows' => array_slice($rows, 0, self::PER_PAGE),
            'type' => $type,
            'page' => $page,
            'hasNext' => count($rows) > self::PER_PAGE,
        ]);
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function new(): Response
    {
        return $this->gate->guard() ?? $this->form([], ['type' => 'page', 'title' => '', 'section' => '', 'order' => '1']);
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function create(): Response
    {
        if ($deny = $this->gate->guard('POST')) {
            return $deny;
        }
        $in = [
            'type' => $this->request->postStr('type'),
            'title' => trim($this->request->postStr('title')),
            'section' => trim($this->request->postStr('section')),
            'order' => trim($this->request->postStr('order')),
        ];
        $slug = trim(substr(Document::slugify($in['title']), 0, 80), '-');
        $errors = [];
        if (!in_array($in['type'], ['page', 'docs'], true)) {
            $errors[] = 'Choose page or docs page.';
        }
        if ($slug === '') {
            $errors[] = 'Give it a title with at least one letter or number.';
        }
        $docs = $in['type'] === 'docs';
        if ($docs) {
            if (preg_match(self::SECTION, $in['section']) !== 1 || strlen($in['section']) > 40 || $in['section'] === 'pages') {
                $errors[] = 'The section may only contain a-z, 0-9 and single hyphens or underscores, up to 40 characters, and cannot be "pages". Example: guide';
            }
            if (preg_match('/^-?\d{1,9}$/D', $in['order']) !== 1) {
                $errors[] = 'The order must be a whole number. Lower numbers come first.';
            }
        }
        if ($errors !== []) {
            return $this->form($errors, $in, 422);
        }

        $dir = $docs ? 'docs/' . $in['section'] : 'pages';
        $stem = $slug;
        for ($n = 2; $this->saver->exists("$dir/$stem.md"); $n++) {
            $stem = "$slug-$n";
        }
        $meta = ['title' => $in['title'], 'slug' => $slug, 'type' => $in['type'], 'status' => 'draft'];
        if ($docs) {
            $meta['docs'] = ['section' => $in['section'], 'order' => (int) $in['order']];
        }
        $this->saver->write("$dir/$stem.md", new Document($meta, ''), $this->gate->email(), 'save');
        return $this->gate->changed(Response::redirect(EditTarget::content($docs ? $in['section'] : 'pages', $stem)->url('edit') . '?done=created'));
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function edit(string $dir, string $file): Response
    {
        return $this->flow->edit(EditTarget::content($dir, $file));
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function save(string $dir, string $file): Response
    {
        return $this->flow->persist(EditTarget::content($dir, $file), 'save');
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function publish(string $dir, string $file): Response
    {
        return $this->flow->persist(EditTarget::content($dir, $file), 'publish');
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function schedule(string $dir, string $file): Response
    {
        return $this->flow->persist(EditTarget::content($dir, $file), 'schedule');
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function overwrite(string $dir, string $file): Response
    {
        $intent = $this->request->postStr('intent');
        return $this->flow->persist(EditTarget::content($dir, $file), in_array($intent, ['publish', 'schedule'], true) ? $intent : 'save', overwrite: true);
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function unpublish(string $dir, string $file): Response
    {
        return $this->flow->unpublish(EditTarget::content($dir, $file));
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function history(string $dir, string $file): Response
    {
        return $this->flow->history(EditTarget::content($dir, $file));
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function restore(string $dir, string $file): Response
    {
        return $this->flow->restore(EditTarget::content($dir, $file));
    }

    /**
     * @param list<string> $errors
     * @param array<string, string> $in
     */
    private function form(array $errors, array $in, int $status = 200): Response
    {
        return $this->screen->render('content/new', 'New page or docs page', ['nav' => 'content', 'errors' => $errors, 'in' => $in], $status);
    }
}
