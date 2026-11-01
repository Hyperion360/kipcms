# Security

This page lists what KipCMS defends, what it leaves to you, and the limits you should know before putting it on the open internet.

## What Is Protected

- **The admin.** Every screen needs a signed-in admin. A stranger gets the same plain 404 for any admin address and any verb that reaches the check, so the screens are not advertised. A signed-in non-admin is sent to the login page. Every write is a POST that carries a session token, and a wrong or missing token is a 403.
- **Your files.** The admin writes only inside `content/`, through one save routine that takes a lock, snapshots the old text, and writes the new one. Uploads are checked for type and size before they land in the media folder.
- **Pages.** Markdown is rendered with raw HTML escaped, and every value a template prints is escaped.

## Guest Endpoints

Three public addresses take a POST from anyone: the members signup (`/members/join`), the analytics intake (`/cms/events`, which exists only when analytics is switched on), and the login form. They have no cookies or login to hijack, so the usual forged-request attack has nothing to ride.

The framework refuses a cross-site post by reading the `Sec-Fetch-Site` header, then `Origin`, then `Referer`. When a request carries none of the three, which is true of old browsers, some privacy tools, and every script, the framework lets it through. That means these endpoints cannot depend on the same-origin check. What actually limits abuse is:

1. **The rate limit.** `rate_limit` in `config.php` counts attempts per address, keyed by the first URL segment (`members`, `cms`). Behind a proxy, set `KIP_TRUSTED_PROXY` so the counter sees the visitor and not the proxy.
2. **The daily cap.** A rate limit bounds one address, not a thousand. The `caps` entry in `config.php` adds a global ceiling on new rows per UTC day: `members_per_day` (default 2000) and `events_per_day` (default 50000). Past the cap the signup form and the intake answer 429 with a `Retry-After` header, and nothing is stored. Set a cap to 0 to turn it off. Both tables are also indexed by time, so the count stays cheap.
3. **Strict validation.** An email must be one plain address. An event must match a fixed list of names and shapes, and a body over 4 KB is refused.

Events older than 180 days are deleted by the tick. Members are kept until you delete them, so the daily cap is also what bounds how fast that table can grow: at the default, at most 2000 rows a day.

The members form on a static copy of the site is a separate decision, covered in `demo/README.md` under "Forms in static mode". The opt-in `/members/join-from-static` route skips the same-origin check on purpose and relies on the three limits above.

## Redirects

A stored redirect can target a path with a query or fragment (`/new?utm_source=old#top`). The path part must be a plain site path. The query and fragment may hold printable ASCII only, with no spaces or backslashes, so a control character such as a carriage return or line feed can never reach a `Location` header. Percent-encode anything else. A target that breaks the rule is refused when the redirect is added, from the command line or the admin.

## Known Limits

- **PATCH and OPTIONS on admin addresses.** The framework router knows four verbs (GET, POST, PUT, DELETE), so a PATCH or OPTIONS request to a real admin address gets the router's 405 with an `Allow` header, while the same verb to an unknown address gets a different `Allow` value. A stranger can use that difference to learn that an admin address exists. It reveals the address only, never content. If that matters to you, drop PATCH and OPTIONS for `/admin` at the web server.
- **Cache clearing for a CDN.** KipCMS clears its own page cache on a write. A CDN in front needs the `X-Kip-Cache-Invalidate` header or a purge of its own. See `docs/deployment.md`.
- **Redirects from dotted or capitalised addresses** cannot fire, because the framework router answers 404 before the redirect lookup.
- **Backups.** `php bin/kip cms:backup` writes private archives but does not copy them off the machine. See `docs/backup.md`.
