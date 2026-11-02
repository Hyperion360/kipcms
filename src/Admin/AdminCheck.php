<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

use Kip\Session;

/**
 * Lets a host app decide who the admin is, from its own session and its own users. The callable
 * takes the session and returns the signed-in admin's email, or null for everyone else. With no
 * callable the admin signs in at /auth/login against the CMS users table, as the demo does.
 */
final class AdminCheck
{
    /** @param (\Closure(Session): ?string)|null $check */
    public function __construct(private readonly ?\Closure $check = null)
    {
    }

    public function custom(): bool
    {
        return $this->check !== null;
    }

    /** The admin's email for this session, or null when the host says this visitor is not one. */
    public function email(Session $session): ?string
    {
        if ($this->check === null) {
            return null;
        }
        $email = ($this->check)($session);
        return is_string($email) && $email !== '' ? $email : null;
    }
}
