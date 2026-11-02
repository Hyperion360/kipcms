<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

use Kip\Cms\Site\Urls;
use Kip\Http\Response;
use Kip\Session;
use Kip\View;

/** Renders admin templates inside the admin layout. Escaping happens in the templates via $this->e(). */
final class Screen
{
    private readonly View $view;

    public function __construct(private readonly Session $session, private readonly Gate $gate, private readonly Urls $urls, private readonly AdminCheck $check)
    {
        $this->view = new View(__DIR__ . '/views');
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, string $title, array $data = [], int $status = 200): Response
    {
        $html = $this->view->render($template, $data + [
            'title' => $title,
            'csrf' => $this->session->csrfToken(),
            'who' => $this->gate->email(),
            'siteHome' => $this->urls->home() ?? $this->urls->blog() ?? '/',
            'logoutUrl' => $this->check->custom() ? '' : $this->urls->logout(),
        ]);
        return new Response($html, $status);
    }
}
