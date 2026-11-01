<?php
declare(strict_types=1);

namespace Kip\Cms\Admin\Controllers;

use Kip\Cms\Admin\Gate;
use Kip\Cms\Admin\Saver;
use Kip\Cms\Admin\Screen;
use Kip\Cms\Document;
use Kip\Database;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Routing\Get;
use Kip\Routing\Post;

/** The smallest authors screen: list and create. A site with no authors cannot publish, so this unblocks the first post. */
final class AuthorsController
{
    public function __construct(
        private readonly Gate $gate,
        private readonly Screen $screen,
        private readonly Request $request,
        private readonly Database $db,
        private readonly Saver $saver,
    ) {
    }

    #[Get]
    #[Post]
    public function index(): Response
    {
        if ($deny = $this->gate->guard()) {
            return $deny;
        }
        $rows = $this->db->all('SELECT a.id, a.name, (SELECT COUNT(*) FROM content_index c WHERE c.author = a.id) AS posts FROM authors a ORDER BY a.name, a.id');
        return $this->screen->render('authors/index', 'Authors', [
            'nav' => 'authors',
            'rows' => $rows,
            'notice' => $this->request->str('done') === 'created' ? 'Author created.' : '',
        ]);
    }

    #[Get]
    #[Post]
    public function new(): Response
    {
        return $this->gate->guard() ?? $this->form([], ['id' => '', 'name' => '', 'bio' => '', 'url' => '']);
    }

    #[Get]
    #[Post]
    public function create(): Response
    {
        if ($deny = $this->gate->guard('POST')) {
            return $deny;
        }
        $in = [
            'id' => trim($this->request->postStr('id')),
            'name' => trim($this->request->postStr('name')),
            'bio' => trim($this->request->postStr('bio')),
            'url' => trim($this->request->postStr('url')),
        ];
        $errors = [];
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $in['id']) !== 1 || strlen($in['id']) > 40) {
            $errors[] = 'The id may only contain a-z, 0-9 and single hyphens, up to 40 characters. Example: jane-doe';
        } elseif ($this->saver->exists('authors/' . $in['id'] . '.md')) {
            $errors[] = 'An author with that id already exists.';
        }
        if ($in['name'] === '' || mb_strlen($in['name']) > 80) {
            $errors[] = 'Give the author a name of up to 80 characters.';
        }
        if ($in['url'] !== '') {
            $parts = parse_url($in['url']);
            if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === '' || preg_match('/\s/', $in['url']) === 1) {
                $errors[] = 'The website must be a full address starting with http:// or https://.';
            }
        }
        if ($errors !== []) {
            return $this->form($errors, $in, 422);
        }
        $meta = ['name' => $in['name']];
        if ($in['bio'] !== '') {
            $meta['bio'] = $in['bio'];
        }
        if ($in['url'] !== '') {
            $meta['url'] = $in['url'];
        }
        $this->saver->write('authors/' . $in['id'] . '.md', new Document($meta, ''), $this->gate->email(), 'save');
        return Response::redirect('/admin/cms/authors?done=created');
    }

    /**
     * @param list<string> $errors
     * @param array{id: string, name: string, bio: string, url: string} $in
     */
    private function form(array $errors, array $in, int $status = 200): Response
    {
        return $this->screen->render('authors/new', 'New author', ['nav' => 'authors', 'errors' => $errors, 'in' => $in], $status);
    }
}
