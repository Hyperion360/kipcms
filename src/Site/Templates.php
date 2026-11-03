<?php
declare(strict_types=1);

namespace Kip\Cms\Site;

use Kip\View;

/**
 * The public site's templates. They live in this package (src/Site/views) and render through
 * their own View, never the host app's, so a host's own pages keep their own template root.
 * A directory of the host's own files wins file by file: a template or layout found there
 * replaces the package one of the same name.
 */
final class Templates
{
    private readonly View $view;

    /** @var (\Closure(array<string, mixed>): string)|null */
    private readonly ?\Closure $layout;

    /**
     * @param callable(array<string, mixed>): string|null $layout the host's page wrapper; null keeps the package layout
     */
    public function __construct(string $overrideDir = '', ?callable $layout = null)
    {
        $this->view = new View(__DIR__ . '/views', '', $overrideDir);
        $this->layout = $layout === null ? null : \Closure::fromCallable($layout);
    }

    /**
     * Renders a full page: the template's body, wrapped by the host's layout callable when one is
     * set, otherwise by the package layout. The callable gets one array: title (the full title), title_parts (page and site: the page title and the site name apart, with an empty page on list pages whose title is only the site name),
     * head (the SEO tags, ready to print), body (the page content, ready to print), nav (list of
     * label, href, current), site (the site name), lang, path (the request path), beacon (the
     * analytics script tag or ''), urls (the Urls map), and stylesheet (the versioned address of the package stylesheet, or '' when it is off). It returns the whole document.
     *
     * @param array<string, mixed> $data
     */
    public function page(string $template, array $data = []): string
    {
        $body = $this->view->render($template, $data);
        $page = [
            'title' => (string) ($data['title'] ?? ''),
            'title_parts' => ['page' => (string) ($data['title_parts']['page'] ?? ''), 'site' => (string) ($data['title_parts']['site'] ?? ($data['site'] ?? ''))],
            'head' => (string) ($data['head'] ?? ''),
            'body' => $body,
            'nav' => $data['nav'] ?? [],
            'site' => (string) ($data['site'] ?? ''),
            'lang' => (string) ($data['lang'] ?? 'en'),
            'path' => (string) ($data['path'] ?? ''),
            'beacon' => (string) ($data['beacon'] ?? ''),
            'urls' => $data['urls'] ?? null,
            'stylesheet' => (string) ($data['stylesheet'] ?? ''),
        ];
        if ($this->layout !== null) {
            return ($this->layout)($page);
        }
        return $this->view->render('layout', $data + ['content' => $body]);
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = []): string
    {
        return $this->view->render($template, $data);
    }
}
