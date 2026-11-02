<?php
declare(strict_types=1);

namespace Kip\Cms\Site;

use Kip\Session;
use Kip\SessionStarter;

/**
 * The session a PHP-served app needs so a login lasts past one request. `new App($config)` with no
 * session keeps it in memory for that request only, which is right for tests and wrong for a
 * browser: the login is forgotten before the next page. Build the session here and pass it in:
 *
 *     $app = new App($config, Sessions::lazy($config, $request->secure));
 *
 * The session starts on first use, so a cached public page never opens one.
 */
final class Sessions
{
    /**
     * Config read: `cms.session_name` (the cookie name, so the app and the CMS do not fight over
     * PHPSESSID) and `session_cookie_samesite` (Lax by default).
     *
     * @param array<string, mixed> $config
     */
    public static function lazy(array $config, bool $secure = false): Session
    {
        $cms = is_array($config['cms'] ?? null) ? $config['cms'] : [];
        $name = $cms['session_name'] ?? null;
        if ($name !== null) {
            if (!is_string($name) || preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $name) !== 1) {
                throw new \InvalidArgumentException('cms.session_name must be a cookie name of letters, digits, dash and underscore, starting with a letter.');
            }
            if (session_status() === PHP_SESSION_NONE) {
                session_name($name);
            }
        }
        $samesite = $config['session_cookie_samesite'] ?? 'Lax';
        return Session::lazy(new SessionStarter($secure, is_string($samesite) ? $samesite : 'Lax'));
    }
}
