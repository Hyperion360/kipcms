<?php
declare(strict_types=1);

namespace Kip\Cms\Site\Controllers;

use Kip\Cms\Site\Frame;
use Kip\Cms\Site\Head;
use Kip\Cms\Site\NotFound;
use Kip\Cms\Query;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Cms\Site\Templates;

final class BlogController
{
    public function __construct(
        private readonly Query $query,
        private readonly Templates $view,
        private readonly Frame $frame,
        private readonly Head $head,
        private readonly NotFound $notFound,
        private readonly Request $request,
    ) {
    }

    public function home(): Response
    {
        return Frame::legacyPage($this->request, '/') ?? $this->feed('/', 1);
    }

    public function homePage(string $n): Response
    {
        return $this->numbered('/', $n, fn(int $page): Response => $this->feed('/', $page));
    }

    public function blog(): Response
    {
        return Frame::legacyPage($this->request, '/blog') ?? $this->feed('/blog', 1);
    }

    public function blogPage(string $n): Response
    {
        return $this->numbered('/blog', $n, fn(int $page): Response => $this->feed('/blog', $page));
    }

    private function feed(string $base, int $page): Response
    {
        $feed = $this->query->feed($page);
        if ($feed['posts'] === [] && $page > 1) {
            return $this->notFound->respond();
        }
        return new Response($this->view->render('blog/index', $this->frame->with($page > 1 ? "Latest Posts (Page $page)" : '', [
            'heading' => 'Latest Posts', 'posts' => $feed['posts'], 'hasNext' => $feed['hasNext'], 'page' => $page, 'base' => $base,
        ], $this->head->home($page, $base))));
    }

    private static function pageSuffix(int $page): string
    {
        return $page > 1 ? " (Page $page)" : '';
    }

    /** @param \Closure(int): Response $render */
    private function numbered(string $base, string $raw, \Closure $render): Response
    {
        $page = Frame::routePage($raw, $base);
        if ($page === null) {
            return $this->notFound->respond();
        }
        return $page instanceof Response ? $page : $render($page);
    }

    public function show(string $slug): Response
    {
        $post = $this->query->post($slug);
        if ($post === null) {
            return $this->notFound->respond();
        }
        return new Response($this->view->render('blog/show', $this->frame->with((string) $post['title'], ['post' => $post], $this->head->post($post))));
    }

    public function tag(string $tag): Response
    {
        return Frame::legacyPage($this->request, "/tag/$tag") ?? $this->tagList($tag, 1);
    }

    public function tagPage(string $tag, string $n): Response
    {
        return $this->numbered("/tag/$tag", $n, fn(int $page): Response => $this->tagList($tag, $page));
    }

    private function tagList(string $tag, int $page): Response
    {
        $feed = $this->query->tag($tag, $page);
        if ($feed['posts'] === []) {
            return $this->notFound->respond();
        }
        return new Response($this->view->render('blog/index', $this->frame->with("Tag: $tag" . self::pageSuffix($page), [
            'heading' => "Posts Tagged $tag", 'posts' => $feed['posts'], 'hasNext' => $feed['hasNext'], 'page' => $page, 'base' => "/tag/$tag",
        ], $this->head->tag($tag, $page))));
    }

    public function author(string $id): Response
    {
        return Frame::legacyPage($this->request, "/author/$id") ?? $this->authorList($id, 1);
    }

    public function authorPage(string $id, string $n): Response
    {
        return $this->numbered("/author/$id", $n, fn(int $page): Response => $this->authorList($id, $page));
    }

    private function authorList(string $id, int $page): Response
    {
        $author = $this->query->author($id, $page);
        if ($author === null || $author['posts'] === []) {
            return $this->notFound->respond();
        }
        return new Response($this->view->render('blog/author', $this->frame->with((string) $author['name'] . self::pageSuffix($page), [
            'author' => $author, 'page' => $page, 'base' => "/author/$id",
        ], $this->head->author($author, $page))));
    }
}
