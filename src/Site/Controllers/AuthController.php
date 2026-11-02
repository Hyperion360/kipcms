<?php
declare(strict_types=1);

namespace Kip\Cms\Site\Controllers;

use Kip\Auth;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Routing\Auth as Authenticated;
use Kip\Routing\Post;
use Kip\Cms\Site\Templates;
use Kip\Cms\Site\Urls;

/** Sign in and out for the admin. Guests post with no session token; the framework's same-origin check covers them. */
final class AuthController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Templates $view,
        private readonly Request $request,
        private readonly Urls $urls,
    ) {
    }

    public function login(): Response
    {
        return new Response($this->view->render('auth/login', ['error' => null, 'email' => '', 'urls' => $this->urls]));
    }

    #[Post]
    public function attempt(): Response
    {
        $email = $this->request->postStr('email');
        if ($this->auth->throttled($email, $this->request->ip)) {
            return new Response($this->view->render('auth/login', ['error' => 'Too many attempts, try again in 15 minutes.', 'email' => $email, 'urls' => $this->urls]), 429);
        }
        if ($this->auth->attempt($email, $this->request->postStr('password'), $this->request->ip)) {
            return Response::redirect('/admin/cms');
        }
        return new Response($this->view->render('auth/login', ['error' => 'Wrong email or password', 'email' => $email, 'urls' => $this->urls]));
    }

    #[Authenticated]
    #[Post]
    public function logout(): Response
    {
        $this->auth->logout();
        return Response::redirect($this->urls->home() ?? $this->urls->login());
    }
}
