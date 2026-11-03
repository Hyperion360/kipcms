# Mount KipCMS in an Existing Kip App

KipCMS is a package, not an app. You add it to a Kip app with Composer and one call.

## Install

KipCMS needs PHP 8.3 or newer with `pdo_sqlite` (and an SQLite build with FTS5), and the Kip framework.

The route table KipCMS relies on is not in a framework release yet, so for now the framework comes from its branch. Both packages live in private GitHub repositories, so Composer needs a GitHub token it can use (see "Private Repositories" below). Add both repositories and allow dev versions in your app's `composer.json`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/Hyperion360/kip.git" },
        { "type": "vcs", "url": "https://github.com/Hyperion360/kipcms.git" }
    ],
    "minimum-stability": "dev",
    "prefer-stable": true
}
```

Then run:

    composer require kip/cms:dev-main kip/framework:dev-feat/route-table

Once the framework releases the route table, KipCMS will require `kip/framework` at `^0.7`, the repositories entries go away, and `minimum-stability` can go back to `stable`. Until then `dev-feat/route-table` is the honest requirement: an older framework has no route table and KipCMS will not mount.

Composer also links `vendor/bin/kipcms`, the command line for an app that has no bin script of its own. It reads `config.php` in the working directory, or `--config=PATH`, or the `KIP_CONFIG` variable, and mounts the site with the options under the config's `cms` key:

    vendor/bin/kipcms cms:reindex
    vendor/bin/kipcms --config=config/cms.php cms:deploy --validate

An app that needs a layout hook or an admin check in its commands writes its own bin script and calls `Kip\Cms\Site\Console::run($argv, $config, $boot, __FILE__)`.

## Mount It

Your front controller builds the app, mounts the site, and hands over the request. This is the whole file:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$config = require __DIR__ . '/../config.php';

$request = Kip\Http\Request::fromGlobals();
$app = Kip\Cms\Site\Site::boot($config, $request);
$app->handle($request)->send();
```

`Site::boot($config, $request, $options = [])` creates `data_dir` (and the folder of each SQLite file in `db`, `cache_db` and `log_db`) when it is missing, builds the `App` with a persistent session, and mounts the site. That order matters: the framework opens `db` when you write `new App($config)`, so on a fresh checkout the folder has to exist first. A host that builds its own `App` calls `Site::prepare($config)` before `new App` and `Site::mount($app)` after.

The config needs `db` (`['dsn' => 'sqlite:/path/cms.sqlite']`), `content_dir`, `data_dir` and `media_dir`. Add `cache_db` for the page cache, and `cms.base_url` (or the Base URL setting in the admin): the sitemap, feed and canonical links need an absolute address, and the sitemap and feed answer 404 until one is set. `demo/config.php` is a complete example. `app_dir` is only needed for `schedule:run` and as the default place `cms:build` writes `dist/` (and, as the parent of `public/`, where it copies static files from). A host with no `app/` folder does not need it: pass `--out=DIR` to `cms:build`, and set `public_dir` in the config (or pass `--assets=DIR`) if the export should carry your own static files such as images. Without either, the build writes the pages and the theme stylesheet only. Then run `vendor/bin/kipcms cms:reindex` and `vendor/bin/kipcms user:create`.

That registers the admin, the public site, the sitemap, the feed and the rest. The sections below cover how to move it, theme it and configure it.

## Mount Options

Options go in the app config under the `cms` key, or as the second argument to `Site::mount`. Put them in the config so the command line, the tick and the web app all see the same addresses.

```php
$config['cms'] = [
    'prefix' => '/help',
    'routes' => ['home' => false, 'search' => false],
];
```

- `prefix`: a path every public address starts with, such as `/help`. Empty by default. No trailing slash.
- `routes`: one entry per surface: `home`, `blog`, `tag`, `author`, `docs`, `search`, `sitemap`, `feed`, `robots`, `stylesheet`, `members`, `events`, `pages`. Each is a path relative to the prefix, or `false` to switch the surface off. A surface that is off is not routed, not listed in the sitemap, not exported, and not linked from templates.
- `views`: a directory of your own templates. A file there replaces the package template of the same name.
- `layout`: see below.
- `admin`: a callable that names the signed-in admin from your own session. See "Sessions and Sign-in". Set it to `false` to leave the admin out: no `/admin` routes and no `/auth/*` sign-in routes are registered, so those addresses answer with the same 404 page as any unknown path. Use it for a host that edits content as files and never needs the web admin.
- `show_tags`: `false` hides the tag line on a post. By default the line shows each tag as a link, or as a plain chip when `routes.tag` is off. Tags still feed related posts and the index either way.
- `runtime_dir` (an app config key, not a mount option): where lock files go. Defaults to the data directory.
- `not_found`: set `false` to keep your own `notFound` handler. Then call `Redirects::response($request)` yourself if you want legacy redirects.

A host that owns `/` keeps its home page by switching off `home`, `pages` and `search` (the page catch-all would swallow every top-level address).

Putting the blog at the root (`'blog' => ''`) works when `pages` is off. Posts then live at `/<slug>`.

Two things do not move. The admin stays at `/admin/cms`, because every admin form, link and test depends on it. The sign-in routes stay at `/auth/login`, `/auth/attempt` and `/auth/logout`, because the framework redirects an unauthenticated request to `/auth/login` and does not let an app choose another address. Both are open to a host that wants to put its own login in front: see the Gate notes in `docs/security.md`.

Change a route and the stored page index and the page cache hold old addresses. Run `php bin/kip cms:reindex` (or `cms:deploy`) after changing the map.

## Listing the Routes

`Site::routes($options = [], $config = [])` returns the routes a mount registers as a list of `"VERB /path"` strings, in registration order, with parameters named (`GET /blog/<slug>`). It takes the same options as `Site::mount` and reads the `cms` key of `$config` the same way, so no app has to boot. Both calls build from one table, and a test holds them equal.

```php
$routes = Site::routes([], $config);
// ['GET /auth/login', 'POST /auth/attempt', ..., 'GET /blog/<slug>', 'GET /<slug>', ...]
```

Use it in a route inventory test: assert that every address your host serves is either in this list or one of your own, and that nothing else claims a path under the prefix. Pass `members_cross_site` in `$config` if you set it, since it adds a route.

## Layout Hook

By default every public page renders inside the package layout. To render the same content inside your own layout, pass a callable:

```php
Site::mount($app, ['layout' => static function (array $page): string {
    return $myView->render('shell', [
        'title' => $page['title'],
        'head' => $page['head'],
        'content' => $page['body'],
        'nav' => $page['nav'],
    ]);
}]);
```

The callable gets one array and returns the whole document as a string:

| Key | What it holds |
|---|---|
| `title` | The full page title, such as `Alpha | My Site`. |
| `title_parts` | The title in two pieces, `['page' => 'Alpha', 'site' => 'My Site']`, so a host that adds its own brand need not strip a suffix. `page` is empty on pages whose title is only the site name, such as the home page and the post list. |
| `head` | The SEO tags (description, canonical, social tags, JSON-LD) as HTML. Print it inside `<head>`. |
| `body` | The page content as HTML. Print it as is. |
| `nav` | A list of `label`, `href` and `current` for each mounted section. |
| `site` | The site name. |
| `lang` | The language tag, for `<html lang>`. |
| `path` | The request path. |
| `stylesheet` | The versioned path of the default theme stylesheet (`/assets/kipcms.css?v=...`), or an empty string when `routes.stylesheet` is off. Link it from your head to reuse the Kip theme; see `docs/design.md`. |
| `beacon` | The analytics script tag, or an empty string when analytics is off. Print it before `</body>`. |
| `urls` | The `Urls` map, for building your own links to mounted surfaces. |

Error pages, search, docs, the members form and the 404 page all go through the same callable. The default layout has no JavaScript, and the hook adds none.

## Sessions and Sign-in

`Site::boot` already passes a persistent session. A host that builds its own `App` must pass one too, or the login is forgotten on the next request:

```php
$request = Kip\Http\Request::fromGlobals();
Site::prepare($config);
$app = new App($config, Kip\Cms\Site\Sessions::lazy($config, $request->secure));
Site::mount($app);
```

Set `cms.session_name` to give the cookie its own name. To let your own users into the admin, pass `admin` to `Site::mount`, a callable that takes the `Session` and returns the admin's email or `null`. The details are in `docs/security.md`.

## Settings From the Host

`base_url`, `name`, `language` and `timezone` can come from your app config under `cms`. They win over `content/settings.json`, which stays the fallback. See "Host app values win" in `docs/file-format.md`.

## Private Repositories

While the repositories are private, `composer require` asks GitHub for a zip of each package, and for a private repository that request answers 404 unless Composer has a token. Create a fine-grained token with read access to the two repositories and run `composer config --global github-oauth.github.com <token>`. A 404 on a zipball URL is this problem, not a missing package. A host that cannot hold a token can clone both repositories beside the app and use `path` repositories instead.

## Known Limits in a Host App

- **A kipsaas-based app cannot install KipCMS yet.** kipsaas pins `kip/framework` to `^0.5.0`, and KipCMS needs the unreleased route table, so Composer finds no version that satisfies both. This resolves when the framework releases the route table, KipCMS moves to `^0.7`, and kipsaas raises its own constraint.
- **A template, config or route change needs `cms:deploy`.** The page cache is cleared by content writes, not by code changes. Run `vendor/bin/kipcms cms:deploy` (or `php bin/kip cms:deploy`) as the last step of a release.
- **Addresses follow titles.** A new post's slug is made from its title until it is edited by hand, so renaming a title before the first save changes the address. After publishing, a slug change writes a redirect from the old address.
- **The session cookie is shared.** KipCMS uses the one session your app starts. Set `cms.session_name` only if your app does not already name its cookie.

## Why Some Things Are Fixed

The admin lives at `/admin/cms` and the sign-in routes at `/auth/*` for the reasons given under Mount Options. The sign-in page and the admin pages are always `lang="en"`, and the sign-in page is not themed by your layout hook, because both are tools for the site owner, not pages for visitors.
