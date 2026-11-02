<?php
declare(strict_types=1);

namespace Kip\Cms\Site\Controllers;

use Kip\Cms\Site\Frame;
use Kip\Cms\Members;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Routing\CrossSite;
use Kip\Routing\Post;
use Kip\Cms\Site\Templates;

/**
 * The public email-capture form. A guest action: the framework's same-origin check rejects
 * cross-site posts, and the rate_limit entry for "members" caps attempts per address.
 * The form carries no per-visitor token because post pages are served from a shared cache.
 */
final class MembersController
{
    public function __construct(
        private readonly Members $members,
        private readonly Templates $view,
        private readonly Frame $frame,
        private readonly Request $request,
    ) {
    }

    #[Post]
    public function join(): Response
    {
        return $this->signup();
    }

    /**
     * The same signup for a static copy of the site on another domain (opt in with config
     * 'members_cross_site'). #[CrossSite] switches off only the framework's same-origin check for
     * this one action: that check guards against forged actions riding a logged-in visitor's
     * cookies, and a guest signup has no cookies to ride. What still applies: the "members" rate
     * limit (the whole /members prefix shares one bucket), the daily cap, and email validation.
     */
    #[Post]
    #[CrossSite]
    public function joinFromStatic(): Response
    {
        return $this->signup();
    }

    private function signup(): Response
    {
        $email = $this->request->postStr('email');
        if ($this->members->atCap()) {
            // Everyone gets the same answer once the day's cap is reached, so it cannot be used to probe the list.
            $seo = ['kind' => 'none', 'title' => 'Subscribe', 'noindex' => true, 'no_canonical' => true];
            return (new Response($this->view->render('members/join', $this->frame->with('Subscribe', ['ok' => false, 'full' => true, 'email' => ''], $seo)), 429))->withHeader('Retry-After', (string) (86400 - time() % 86400));
        }
        $added = $this->members->add($email, $this->request->postStr('source'), $this->request->ip);
        $seo = ['kind' => 'none', 'title' => 'Subscribe', 'noindex' => true, 'no_canonical' => true];
        if ($added === null) {
            return new Response($this->view->render('members/join', $this->frame->with('Subscribe', ['ok' => false, 'email' => trim($email)], $seo)), 422);
        }
        // A repeat gets the same page as a first signup, so the form cannot be used to probe the list.
        return new Response($this->view->render('members/join', $this->frame->with('Thanks', ['ok' => true, 'email' => ''], $seo)));
    }
}
