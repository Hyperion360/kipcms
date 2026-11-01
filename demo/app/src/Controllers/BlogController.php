<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Frame;
use App\Head;
use App\NotFound;
use Kip\Cms\Query;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\View;

final class BlogController
{
    public function __construct(
        private readonly Query $query,
        private readonly View $view,
        private readonly Frame $frame,
        private readonly Head $head,
        private readonly Request $request,
    ) {
    }

    public function home(): Response
    {
        $page = Frame::page($this->request);
        $feed = $this->query->feed($page);
        if ($feed['posts'] === [] && $page > 1) {
            return NotFound::response($this->view, $this->frame);
        }
        return new Response($this->view->render('blog/index', $this->frame->with('', [
            'heading' => 'Latest Posts', 'posts' => $feed['posts'], 'hasNext' => $feed['hasNext'], 'page' => $page, 'base' => $this->request->path,
        ], $this->head->home($page))));
    }

    public function show(string $slug): Response
    {
        $post = $this->query->post($slug);
        if ($post === null) {
            return NotFound::response($this->view, $this->frame);
        }
        return new Response($this->view->render('blog/show', $this->frame->with((string) $post['title'], ['post' => $post], $this->head->post($post))));
    }

    public function tag(string $tag): Response
    {
        $page = Frame::page($this->request);
        $feed = $this->query->tag($tag, $page);
        if ($feed['posts'] === []) {
            return NotFound::response($this->view, $this->frame);
        }
        return new Response($this->view->render('blog/index', $this->frame->with("Tag: $tag", [
            'heading' => "Posts Tagged $tag", 'posts' => $feed['posts'], 'hasNext' => $feed['hasNext'], 'page' => $page, 'base' => $this->request->path,
        ], $this->head->tag($tag, $page))));
    }

    public function author(string $id): Response
    {
        $page = Frame::page($this->request);
        $author = $this->query->author($id, $page);
        if ($author === null) {
            return NotFound::response($this->view, $this->frame);
        }
        return new Response($this->view->render('blog/author', $this->frame->with((string) $author['name'], [
            'author' => $author, 'page' => $page, 'base' => $this->request->path,
        ], $this->head->author($author, $page))));
    }
}
