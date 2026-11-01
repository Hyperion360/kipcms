<?php
declare(strict_types=1);

namespace Kip\Cms\Admin\Controllers;

use Kip\Cms\Admin\EditFlow;
use Kip\Cms\Admin\EditTarget;
use Kip\Cms\Admin\Gate;
use Kip\Cms\Admin\Saver;
use Kip\Cms\Admin\Screen;
use Kip\Cms\Document;
use Kip\Database;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Routing\Delete;
use Kip\Routing\Get;
use Kip\Routing\Post;
use Kip\Routing\Put;

final class PostsController
{
    private const PER_PAGE = 20;
    private const STATUSES = ['draft', 'scheduled', 'published'];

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
        $status = $this->request->str('status');
        $status = in_array($status, self::STATUSES, true) ? $status : '';
        $page = max(1, (int) $this->request->str('page'));

        // The Scheduled section above the table shows scheduled posts, so the unfiltered table leaves them out.
        $where = "type = 'post' AND path LIKE 'posts/%'" . ($status !== '' ? ' AND status = ?' : " AND status != 'scheduled'");
        $params = $status !== '' ? [$status] : [];
        $rows = $this->db->all(
            "SELECT path, title, slug, status, author, published_at, updated_at FROM content_index WHERE $where
             ORDER BY (published_at_utc = '') DESC, published_at_utc DESC, path DESC LIMIT " . (self::PER_PAGE + 1) . ' OFFSET ' . (($page - 1) * self::PER_PAGE),
            $params,
        );
        $hasNext = count($rows) > self::PER_PAGE;
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->all("SELECT status, COUNT(*) AS n FROM content_index WHERE type = 'post' AND path LIKE 'posts/%' GROUP BY status") as $c) {
            $counts[(string) $c['status']] = (int) $c['n'];
        }
        return $this->screen->render('posts/index', 'Posts', [
            'nav' => 'posts',
            'rows' => array_slice($rows, 0, self::PER_PAGE),
            'status' => $status,
            'page' => $page,
            'hasNext' => $hasNext,
            'counts' => $counts,
            'scheduled' => $status === '' && $page === 1 ? $this->db->all(
                "SELECT path, title, published_at FROM content_index WHERE type = 'post' AND path LIKE 'posts/%' AND status = 'scheduled'
                 ORDER BY published_at_utc, path",
            ) : [],
            'notice' => $this->notice(),
        ]);
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function new(): Response
    {
        return $this->gate->guard() ?? $this->screen->render('posts/new', 'New post', ['nav' => 'posts', 'error' => null, 'title_value' => '']);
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
        $title = trim($this->request->postStr('title'));
        $slug = substr(Document::slugify($title), 0, 80);
        $slug = trim($slug, '-');
        if ($slug === '') {
            return $this->screen->render('posts/new', 'New post', ['nav' => 'posts', 'error' => 'Give the post a title with at least one letter or number.', 'title_value' => $title], 422);
        }
        $stem = $this->saver->now()->format('Y-m-d') . '-' . $slug;
        for ($n = 2; $this->saver->exists("posts/$stem.md"); $n++) {
            $stem = $this->saver->now()->format('Y-m-d') . '-' . $slug . '-' . $n;
        }
        $this->saver->write("posts/$stem.md", new Document(['title' => $title, 'slug' => $slug, 'status' => 'draft'], ''), $this->gate->email(), 'save');
        return $this->gate->changed(Response::redirect("/admin/cms/posts/edit/$stem?done=created"));
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function edit(string $file): Response
    {
        return $this->flow->edit(EditTarget::post($file));
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function save(string $file): Response
    {
        return $this->flow->persist(EditTarget::post($file), 'save');
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function publish(string $file): Response
    {
        return $this->flow->persist(EditTarget::post($file), 'publish');
    }

    /** Saves what the person reviewed on the conflict screen over the newer file. */
    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function overwrite(string $file): Response
    {
        $intent = $this->request->postStr('intent');
        return $this->flow->persist(EditTarget::post($file), in_array($intent, ['publish', 'schedule'], true) ? $intent : 'save', overwrite: true);
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function schedule(string $file): Response
    {
        return $this->flow->persist(EditTarget::post($file), 'schedule');
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function unpublish(string $file): Response
    {
        return $this->flow->unpublish(EditTarget::post($file));
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function history(string $file): Response
    {
        return $this->flow->history(EditTarget::post($file));
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function restore(string $file): Response
    {
        return $this->flow->restore(EditTarget::post($file));
    }

    private function notice(): string
    {
        return ['created' => 'Draft created.'][$this->request->str('done')] ?? '';
    }
}
