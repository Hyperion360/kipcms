# Security

This page lists what KipCMS defends, what it leaves to you, and the limits you should know before putting it on the open internet.

## What Is Protected

- **The admin.** Every screen needs a signed-in admin. A stranger gets the same plain 404 for any admin address and any verb that reaches the check, so the screens are not advertised. A signed-in non-admin is sent to the login page. Every write is a POST that carries a session token, and a wrong or missing token is a 403.
- **Your files.** The admin writes only inside `content/`, through one save routine that takes a lock, snapshots the old text, and writes the new one. Uploads are checked for type and size before they land in the media folder.
- **Pages.** Markdown is rendered with raw HTML escaped, and every value a template prints is escaped.

## Sessions and Sign-in in a Host App

The admin trusts the session it is given. Three things matter when you mount KipCMS in an app that already has its own.

- **The session must persist.** `new App($config)` with no session keeps it in memory for one request, so a login is forgotten before the next page. Pass `Kip\Cms\Site\Sessions::lazy($config, $request->secure)` as the second argument. It starts the native session on first use, so cached public pages never open one. The demo does this in `demo/public/index.php`, and `tests/DemoLoginTest.php` logs in over a real PHP server to prove it.
- **The cookie name is yours to choose.** Set `cms.session_name` in the app config (letters, digits, dash, underscore) and `Sessions::lazy` names the cookie before the session starts, so the CMS and the host do not share `PHPSESSID` by accident. If your app already builds its own `Kip\Session`, pass that to `new App` and skip `Sessions`.
- **Who counts as an admin.** By default an admin is a row in the CMS `users` table with `is_admin = 1`, signed in at `/auth/login`. To use your own users instead, pass `admin` to `Site::mount`: a callable that takes the `Session` and returns the signed-in admin's email, or `null` for anyone else. While it is set the CMS users table is ignored, a stranger gets the same plain 404, and the admin hides its own log-out button because signing out belongs to your app. The CSRF check still runs against the same session.

`/auth/login` is open to anyone while the admin is on: it is how you sign in, and the framework throttles attempts per email and address, and an unknown email costs the same work as a wrong password. If the sign-in page should not exist on a site (a host that signs people in elsewhere), pass the `admin` option and block `/auth/*` at your web server.

The admin lives at `/admin/cms` and the sign-in routes at `/auth/login`, `/auth/attempt` and `/auth/logout`. These do not move: the framework redirects to `/auth/login` by itself and the admin's forms, links and tests all assume the one prefix.

## Guest Endpoints

Three public addresses take a POST from anyone: the members signup (`/members/join`), the analytics intake (`/cms/events`, which exists only when analytics is switched on), and the login form. They have no cookies or login to hijack, so the usual forged-request attack has nothing to ride.

The framework refuses a cross-site post by reading the `Sec-Fetch-Site` header, then `Origin`, then `Referer`. When a request carries none of the three, which is true of old browsers, some privacy tools, and every script, the framework lets it through. That means these endpoints cannot depend on the same-origin check. What actually limits abuse is:

1. **The rate limit.** `rate_limit` in `config.php` counts attempts per address, keyed by the first URL segment (`members`, `cms`). Behind a proxy, set `KIP_TRUSTED_PROXY` so the counter sees the visitor and not the proxy.
2. **The daily cap.** A rate limit bounds one address, not a thousand. The `caps` entry in `config.php` adds a global ceiling on new rows per UTC day: `members_per_day` (default 2000) and `events_per_day` (default 50000). Past the cap the signup form and the intake answer 429 with a `Retry-After` header, and nothing is stored. Set a cap to 0 to turn it off. Both tables are also indexed by time, so the count stays cheap.

   The cap has a cost you should know about. It counts every new row, whoever sent it, so someone who sends enough junk can use up the day's allowance and lock real visitors out until 00:00 UTC. A stranger who knows your cap can do this from many addresses, and the per-address rate limit will not stop them. No reserve is held back for real visitors: there is no cheap way to tell a real signup from a fake one. An address already on the list adds no row, so it does not use up the cap, and anyone who signed up earlier is already a member whatever the form says. If you are hit, raise the cap in `config.php` for the day, or set it to 0 and block the abuse at the web server. A lock-out loses new signups and new events for that day only, and never touches stored data.
3. **Strict validation.** An email must be one plain address. An event must match a fixed list of names and shapes, and a body over 4 KB is refused.

Events older than 180 days are deleted by the tick. Members are kept until you delete them, so the daily cap is also what bounds how fast that table can grow: at the default, at most 2000 rows a day.

The members form on a static copy of the site is a separate decision, covered in `demo/README.md` under "Forms in static mode". The opt-in `/members/join-from-static` route skips the same-origin check on purpose and relies on the three limits above.

## Redirects

A stored redirect can target a path with a query or fragment (`/new?utm_source=old#top`). The path part must be a plain site path. The query and fragment may hold printable ASCII only, with no spaces or backslashes, so a control character such as a carriage return or line feed can never reach a `Location` header. Percent-encode anything else. A target that breaks the rule is refused when the redirect is added, from the command line or the admin.

Redirects answer GET and HEAD only, in one hop. Old addresses with a dot or a capital letter (`/old.html`, `/About`) redirect too: the app registers the framework's not-found hook, which looks the path up in the redirect table before the plain 404. A path with no stored redirect gets the same 404 as before.

## Known Limits

- **Admin addresses can still be told apart from unknown ones in one way.** The way is PATCH and OPTIONS. The framework router knows four verbs (GET, POST, PUT, DELETE), so a PATCH or OPTIONS request to a real admin address gets the router's 405 with an `Allow` header, while the same verb to an unknown address gets a 404. The framework option `guest_verb_mismatch_as_404` would hide this, but it only covers routes marked with the framework's `#[Auth]` attribute, and the admin cannot use that attribute: it answers a stranger on the right verb with a redirect to the login page, which would replace the 404 every stranger gets today. For GET, HEAD, POST, PUT and DELETE a stranger gets the same response, status, body and headers, at a real admin address and at an unknown one: the Gate answers with the site's own styled 404 page, the same renderer every unknown path uses. Either way the leak reveals that an address exists, never any content. If that matters to you, drop PATCH and OPTIONS for `/admin` at the web server and answer every `/admin` miss with one fixed 404 there.
- **Cache clearing for a CDN.** KipCMS clears its own page cache on a write. A CDN in front needs the `X-Kip-Cache-Invalidate` header or a purge of its own. See `docs/deployment.md`.
- **Backups.** `php bin/kip cms:backup` writes private archives but does not copy them off the machine. See `docs/backup.md`.
