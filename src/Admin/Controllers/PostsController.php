<?php
declare(strict_types=1);

namespace Kip\Cms\Admin\Controllers;

use Kip\Cms\Admin\ConflictException;
use Kip\Cms\Admin\PostForm;
use Kip\Cms\Admin\Gate;
use Kip\Cms\Admin\Saver;
use Kip\Cms\Admin\Screen;
use Kip\Cms\Document;
use Kip\Cms\Iso8601;
use Kip\Cms\ValidationReport;
use Kip\Cms\Validator;
use Kip\Database;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Routing\Get;
use Kip\Routing\Post;

final class PostsController
{
    private const PER_PAGE = 20;
    private const STATUSES = ['draft', 'scheduled', 'published'];
    private const NOTICES = ['saved' => 'Saved.', 'published' => 'Published. The post is live.', 'created' => 'Draft created.'];

    public function __construct(
        private readonly Gate $gate,
        private readonly Screen $screen,
        private readonly Request $request,
        private readonly Database $db,
        private readonly Saver $saver,
        private readonly Validator $validator,
    ) {
    }

    #[Get]
    #[Post]
    public function index(): Response
    {
        if ($deny = $this->gate->guard()) {
            return $deny;
        }
        $status = $this->request->str('status');
        $status = in_array($status, self::STATUSES, true) ? $status : '';
        $page = max(1, (int) $this->request->str('page'));

        $where = "type = 'post' AND path LIKE 'posts/%'" . ($status !== '' ? ' AND status = ?' : '');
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
            'notice' => $this->notice(),
        ]);
    }

    #[Get]
    #[Post]
    public function new(): Response
    {
        return $this->gate->guard() ?? $this->screen->render('posts/new', 'New post', ['nav' => 'posts', 'error' => null, 'title_value' => '']);
    }

    #[Get]
    #[Post]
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
        return Response::redirect("/admin/cms/posts/edit/$stem?done=created");
    }

    #[Get]
    #[Post]
    public function edit(string $file): Response
    {
        if ($deny = $this->gate->guard()) {
            return $deny;
        }
        $doc = $this->saver->load("posts/$file.md");
        if ($doc === null) {
            return new Response('Page not found', 404);
        }
        return $this->editor($file, $doc, $doc, null);
    }

    #[Get]
    #[Post]
    public function save(string $file): Response
    {
        return $this->persist($file, publish: false);
    }

    #[Get]
    #[Post]
    public function publish(string $file): Response
    {
        return $this->persist($file, publish: true);
    }

    /** Saves what the person reviewed on the conflict screen over the newer file. */
    #[Get]
    #[Post]
    public function overwrite(string $file): Response
    {
        return $this->persist($file, publish: $this->request->postStr('intent') === 'publish', overwrite: true);
    }

    private function persist(string $file, bool $publish, bool $overwrite = false): Response
    {
        if ($deny = $this->gate->guard('POST')) {
            return $deny;
        }
        $rel = "posts/$file.md";
        $current = $this->saver->load($rel);
        if ($current === null) {
            return new Response('Page not found', 404);
        }
        $status = $publish ? 'published' : (string) ($current->meta['status'] ?? 'draft');
        $candidate = PostForm::apply($current, [
            'title' => $this->request->postStr('title'),
            'slug' => $this->request->postStr('slug'),
            'summary' => $this->request->postStr('summary'),
            'author' => $this->request->postStr('author'),
            'tags' => $this->request->postStr('tags'),
            'body' => $this->request->postStr('body'),
            'original_title' => $this->request->postStr('original_title'),
        ], $status);
        if ($publish) {
            $candidate = $candidate->withMeta($this->withPublishedAt($candidate->meta));
        }

        $now = $this->saver->now();
        $violations = $publish ? $this->validator->forPublish($candidate, $now) : $this->validator->validate($candidate, $now);
        if ($violations !== []) {
            $report = (new ValidationReport())->add($violations);
            return $this->editor($file, $candidate, $current, $report, 422, $this->request->postStr('original_title'));
        }

        $expected = $this->request->postStr('file_hash');
        try {
            $this->saver->write($rel, $candidate, $this->gate->email(), $overwrite ? 'overwrite' : ($publish ? 'publish' : 'save'), $expected !== '' ? $expected : $current->hash());
        } catch (ConflictException $c) {
            return $this->conflict($file, $candidate, $c, $publish);
        }
        return Response::redirect("/admin/cms/posts/edit/$file?done=" . ($publish ? 'published' : 'saved'));
    }

    /**
     * Publishing means live now: a missing or future date becomes the current time in the site
     * timezone. A past date (an older draft being released, an import) is kept.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function withPublishedAt(array $meta): array
    {
        $now = $this->saver->now();
        $at = $meta['published_at'] ?? null;
        $when = is_string($at) && $at !== '' ? Iso8601::parse($at) : null;
        if ($when === null || $when > $now) {
            $meta['published_at'] = $now->format('Y-m-d\TH:i:sP');
        }
        return $meta;
    }

    private function conflict(string $file, Document $mine, ConflictException $c, bool $publish): Response
    {
        try {
            $theirs = Document::fromString($c->currentRaw, "posts/$file.md");
        } catch (\Kip\Cms\FrontmatterException) {
            $theirs = new Document(['title' => '(the newer file cannot be read as a post)'], $c->currentRaw);
        }
        return $this->screen->render('posts/conflict', 'Edit conflict', [
            'nav' => 'posts',
            'stem' => $file,
            'mine' => $mine,
            'theirs' => $theirs,
            'theirHash' => $c->currentHash(),
            'originalTitle' => $this->request->postStr('original_title'),
            'publish' => $publish,
        ], 409);
    }

    private function editor(string $file, Document $shown, Document $onDisk, ?ValidationReport $report, int $status = 200, ?string $originalTitle = null): Response
    {
        $authors = $this->db->all('SELECT id, name FROM authors ORDER BY name, id');
        $author = $shown->meta['author'] ?? '';
        $tags = $shown->meta['tags'] ?? [];
        return $this->screen->render('posts/edit', 'Edit post', [
            'nav' => 'posts',
            'stem' => $file,
            'doc' => $shown,
            'slug' => is_string($shown->meta['slug'] ?? null) ? $shown->meta['slug'] : $shown->slug(),
            'status' => (string) ($onDisk->meta['status'] ?? 'draft'),
            'author' => is_string($author) ? $author : '',
            'authors' => $authors,
            'tags' => is_array($tags) ? implode(', ', array_map('strval', $tags)) : '',
            'fileHash' => $onDisk->hash(),
            'originalTitle' => $originalTitle ?? (string) ($onDisk->meta['title'] ?? ''),
            'report' => $report,
            'notice' => $this->notice(),
        ], $status);
    }

    private function notice(): string
    {
        return self::NOTICES[$this->request->str('done')] ?? '';
    }
}
