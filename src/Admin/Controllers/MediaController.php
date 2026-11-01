<?php
declare(strict_types=1);

namespace Kip\Cms\Admin\Controllers;

use Kip\Cms\Admin\Gate;
use Kip\Cms\Admin\Screen;
use Kip\Cms\Media;
use Kip\Cms\MediaException;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Routing\Delete;
use Kip\Routing\Get;
use Kip\Routing\Post;
use Kip\Routing\Put;

/**
 * Upload, list and re-describe media. The media path travels as a form field, never in the URL,
 * because it holds slashes and dots.
 */
final class MediaController
{
    public function __construct(
        private readonly Gate $gate,
        private readonly Screen $screen,
        private readonly Request $request,
        private readonly Media $media,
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
        $done = $this->request->str('done');
        return $this->list([], match ($done) {
            'uploaded' => 'File uploaded.',
            'alt' => 'Alt text saved.',
            default => '',
        });
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function upload(): Response
    {
        if ($deny = $this->gate->guard('POST')) {
            return $deny;
        }
        try {
            $this->media->add($this->request->file('file'), $this->request->postStr('alt'), $this->gate->email());
        } catch (MediaException $e) {
            return $this->list([$e->getMessage()], '', 422);
        }
        return $this->gate->changed(Response::redirect('/admin/cms/media?done=uploaded'));
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function alt(): Response
    {
        if ($deny = $this->gate->guard('POST')) {
            return $deny;
        }
        $path = $this->request->postStr('path');
        if (!$this->media->exists($path)) {
            return new Response('Page not found', 404);
        }
        try {
            $this->media->setAlt($path, $this->request->postStr('alt'));
        } catch (MediaException $e) {
            return $this->list([$e->getMessage()], '', 422);
        }
        return $this->gate->changed(Response::redirect('/admin/cms/media?done=alt'));
    }

    /** @param list<string> $errors */
    private function list(array $errors, string $notice, int $status = 200): Response
    {
        return $this->screen->render('media', 'Media', [
            'nav' => 'media',
            'errors' => $errors,
            'notice' => $notice,
            'rows' => $this->media->all(),
            'total' => $this->media->count(),
            'extensions' => Media::EXTENSIONS,
        ], $status);
    }
}
