<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

use Kip\Auth;
use Kip\Database;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Session;

/**
 * The one door into /admin/cms. Called first by every admin action.
 *
 * - No valid login (no session, a revoked one, a missing users table): the site's own 404
 *   (MissPage), the same one an unknown address gets, so the admin's existence is not confirmed to strangers. The framework's own
 *   #[Auth] gate answers guests with a redirect, which would reveal the route,
 *   so the CMS checks the session itself through the framework's Auth class.
 * - Logged in but not an admin: redirect to the login page. Read from the
 *   database on every request, and anything but an explicit 1 is refused.
 * - A POST action: the session CSRF token must match, else 403.
 */
final class Gate
{
    public const INVALIDATE_HEADER = 'X-Kip-Cache-Invalidate';

    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Request $request,
        private readonly Database $db,
        private readonly MissPage $miss,
        private readonly AdminCheck $check,
    ) {
    }

    /**
     * Null means the request may proceed. $verb is the one verb the action serves: the
     * router would answer a wrong verb with a 405 before this runs, which would confirm
     * the route to a stranger, so admin actions accept GET, POST, PUT and DELETE at the router and
     * the verb is enforced here, after the login check. PUT and DELETE are declared only so they
     * reach this check. PATCH and OPTIONS have no router attribute and still get the router's 405.
     */
    public function guard(string $verb = 'GET'): ?Response
    {
        if ($this->check->custom()) {
            // The host decides who is an admin; a stranger gets the same 404 as without a login.
            if ($this->check->email($this->session) === null) {
                return $this->miss->respond($this->request);
            }
        } else {
            if ($this->session->get('user_id') === null || !$this->auth->sessionValid()) {
                return $this->miss->respond($this->request);
            }
            if (!$this->isAdmin()) {
                return Response::redirect('/auth/login');
            }
        }
        $method = $this->request->method === 'HEAD' ? 'GET' : $this->request->method;
        if ($method !== $verb) {
            return (new Response('Method not allowed', 405))->withHeader('Allow', $verb);
        }
        if ($verb === 'POST' && !$this->session->validateCsrf($this->request->postStr('_token'))) {
            return new Response('Invalid or missing CSRF token', 403);
        }
        return null;
    }

    /**
     * Marks a response as the result of a successful write. External caches in front of the
     * dynamic site (a CDN, a reverse proxy) can purge on this header; ours is already purged.
     * The value is a wildcard: any content, redirect or setting write can change any page.
     */
    public function changed(Response $response): Response
    {
        return $response->withHeader(self::INVALIDATE_HEADER, '/*');
    }

    /** Who is signed in, for "saved_by" and the header. */
    public function email(): string
    {
        if ($this->check->custom()) {
            return (string) $this->check->email($this->session);
        }
        return (string) ($this->auth->user()['email'] ?? '');
    }

    private function isAdmin(): bool
    {
        $row = $this->db->one('SELECT is_admin FROM users WHERE id = ?', [$this->session->get('user_id')]);
        return $row !== null && (string) $row['is_admin'] === '1';
    }
}
