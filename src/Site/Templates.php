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

    public function __construct(string $overrideDir = '')
    {
        $this->view = new View(__DIR__ . '/views', '', $overrideDir);
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = []): string
    {
        return $this->view->render($template, $data);
    }
}
