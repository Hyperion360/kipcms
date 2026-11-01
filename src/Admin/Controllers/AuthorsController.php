<?php
declare(strict_types=1);

namespace Kip\Cms\Admin\Controllers;

use Kip\Cms\Admin\ConflictException;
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

/** Authors: list, create, edit and delete. Each author is the file content/authors/<id>.md. */
final class AuthorsController
{
    private const NOTICES = ['created' => 'Author created.', 'saved' => 'Author saved.', 'deleted' => 'Author deleted. The old file is kept in history.'];
    private const ID = '/^[a-z0-9]+(-[a-z0-9]+)*$/D';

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
    #[Put]
    #[Delete]
    public function index(): Response
    {
        if ($deny = $this->gate->guard()) {
            return $deny;
        }
        $rows = $this->db->all('SELECT a.id, a.name, (SELECT COUNT(*) FROM content_index c WHERE c.author = a.id) AS posts FROM authors a ORDER BY a.name, a.id');
        return $this->screen->render('authors/index', 'Authors', [
            'nav' => 'authors',
            'rows' => $rows,
            'notice' => self::NOTICES[$this->request->str('done')] ?? '',
            'error' => $this->request->str('refused') === '1' ? 'That author still has posts. Move them to another author first.' : '',
        ]);
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function new(): Response
    {
        return $this->gate->guard() ?? $this->form(null, [], ['id' => '', 'name' => '', 'bio' => '', 'url' => '']);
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
        $in = $this->input();
        $errors = $this->check($in);
        if (preg_match(self::ID, $in['id']) !== 1 || strlen($in['id']) > 40) {
            $errors[] = 'The id may only contain a-z, 0-9 and single hyphens, up to 40 characters. Example: jane-doe';
        } elseif ($this->saver->exists('authors/' . $in['id'] . '.md')) {
            $errors[] = 'An author with that id already exists.';
        }
        if ($errors !== []) {
            return $this->form(null, $errors, $in, 422);
        }
        $this->saver->write('authors/' . $in['id'] . '.md', new Document($this->meta([], $in), ''), $this->gate->email(), 'save');
        return $this->gate->changed(Response::redirect('/admin/cms/authors?done=created'));
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function edit(string $id): Response
    {
        if ($deny = $this->gate->guard()) {
            return $deny;
        }
        $doc = $this->saver->load("authors/$id.md");
        if ($doc === null) {
            return new Response('Page not found', 404);
        }
        return $this->form($doc, [], [
            'id' => $id,
            'name' => $this->text($doc->meta['name'] ?? ''),
            'bio' => $this->text($doc->meta['bio'] ?? ''),
            'url' => $this->text($doc->meta['url'] ?? ''),
        ]);
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function update(string $id): Response
    {
        if ($deny = $this->gate->guard('POST')) {
            return $deny;
        }
        $rel = "authors/$id.md";
        $doc = $this->saver->load($rel);
        if ($doc === null) {
            return new Response('Page not found', 404);
        }
        $in = ['id' => $id] + $this->input();
        $errors = $this->check($in);
        if ($errors !== []) {
            return $this->form($doc, $errors, $in, 422);
        }
        $expected = $this->request->postStr('file_hash');
        try {
            $this->saver->write($rel, $doc->withMeta($this->meta($doc->meta, $in)), $this->gate->email(), 'save', $expected !== '' ? $expected : $doc->hash());
        } catch (ConflictException) {
            return $this->form($doc, ['The file changed while you were editing. Your changes were not saved. Reload this page to see the newer version.'], $in, 409);
        }
        return $this->gate->changed(Response::redirect('/admin/cms/authors?done=saved'));
    }

    /** Refused while any content file names this author, so no post is left pointing at nobody. */
    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function delete(string $id): Response
    {
        if ($deny = $this->gate->guard('POST')) {
            return $deny;
        }
        if ($this->saver->load("authors/$id.md") === null) {
            return new Response('Page not found', 404);
        }
        $refusal = $this->saver->deleteAuthor("authors/$id.md", $this->gate->email(), function () use ($id): ?string {
            $n = (int) ($this->db->one('SELECT COUNT(*) AS n FROM content_index WHERE author = ?', [$id])['n'] ?? 0);
            return $n > 0 ? "KIP_E_AUTHOR_IN_USE: $n document(s) still name this author" : null;
        });
        return $refusal === null
            ? $this->gate->changed(Response::redirect('/admin/cms/authors?done=deleted'))
            : Response::redirect('/admin/cms/authors?refused=1');
    }

    /** @return array{id: string, name: string, bio: string, url: string} */
    private function input(): array
    {
        return [
            'id' => trim($this->request->postStr('id')),
            'name' => trim($this->request->postStr('name')),
            'bio' => trim($this->request->postStr('bio')),
            'url' => trim($this->request->postStr('url')),
        ];
    }

    /**
     * @param array{id: string, name: string, bio: string, url: string} $in
     * @return list<string>
     */
    private function check(array $in): array
    {
        $errors = [];
        if ($in['name'] === '' || mb_strlen($in['name']) > 80) {
            $errors[] = 'Give the author a name of up to 80 characters.';
        }
        if ($in['url'] !== '') {
            $parts = parse_url($in['url']);
            if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === '' || preg_match('/\s/', $in['url']) === 1) {
                $errors[] = 'The website must be a full address starting with http:// or https://.';
            }
        }
        return $errors;
    }

    /**
     * Keeps every key the form does not carry (avatar, same_as, anything an agent added).
     *
     * @param array<string, mixed> $current
     * @param array{id: string, name: string, bio: string, url: string} $in
     * @return array<string, mixed>
     */
    private function meta(array $current, array $in): array
    {
        $meta = $current;
        $meta['name'] = $in['name'];
        foreach (['bio', 'url'] as $k) {
            if ($in[$k] === '') {
                unset($meta[$k]);
            } else {
                $meta[$k] = $in[$k];
            }
        }
        return $meta;
    }

    private function text(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /**
     * @param list<string> $errors
     * @param array{id: string, name: string, bio: string, url: string} $in
     */
    private function form(?Document $existing, array $errors, array $in, int $status = 200): Response
    {
        return $this->screen->render('authors/new', $existing === null ? 'New author' : 'Edit author', [
            'nav' => 'authors',
            'errors' => $errors,
            'in' => $in,
            'editing' => $existing !== null,
            'fileHash' => $existing?->hash() ?? '',
        ], $status);
    }
}
