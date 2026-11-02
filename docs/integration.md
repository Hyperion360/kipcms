# Mount KipCMS in an Existing Kip App

KipCMS is a package, not an app. You add it to a Kip app with one call, after `new App($config)`:

```php
use Kip\Cms\Site\Site;

$app = new App($config);
Site::mount($app);
```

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
- `routes`: one entry per surface: `home`, `blog`, `tag`, `author`, `docs`, `search`, `sitemap`, `feed`, `robots`, `members`, `events`, `pages`. Each is a path relative to the prefix, or `false` to switch the surface off. A surface that is off is not routed, not listed in the sitemap, not exported, and not linked from templates.
- `views`: a directory of your own templates. A file there replaces the package template of the same name.
- `layout`: see below.
- `admin`: a callable that names the signed-in admin from your own session. See "Sessions and Sign-in".
- `runtime_dir` (an app config key, not a mount option): where lock files go. Defaults to the data directory.
- `not_found`: set `false` to keep your own `notFound` handler. Then call `Redirects::response($request)` yourself if you want legacy redirects.

A host that owns `/` keeps its home page by switching off `home`, `pages` and `search` (the page catch-all would swallow every top-level address).

Putting the blog at the root (`'blog' => ''`) works when `pages` is off. Posts then live at `/<slug>`.

Two things do not move. The admin stays at `/admin/cms`, because every admin form, link and test depends on it. The sign-in routes stay at `/auth/login`, `/auth/attempt` and `/auth/logout`, because the framework redirects an unauthenticated request to `/auth/login` and does not let an app choose another address. Both are open to a host that wants to put its own login in front: see the Gate notes in `docs/security.md`.

Change a route and the stored page index and the page cache hold old addresses. Run `php bin/kip cms:reindex` (or `cms:deploy`) after changing the map.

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
| `head` | The SEO tags (description, canonical, social tags, JSON-LD) as HTML. Print it inside `<head>`. |
| `body` | The page content as HTML. Print it as is. |
| `nav` | A list of `label`, `href` and `current` for each mounted section. |
| `site` | The site name. |
| `lang` | The language tag, for `<html lang>`. |
| `path` | The request path. |
| `beacon` | The analytics script tag, or an empty string when analytics is off. Print it before `</body>`. |
| `urls` | The `Urls` map, for building your own links to mounted surfaces. |

Error pages, search, docs, the members form and the 404 page all go through the same callable. The default layout has no JavaScript, and the hook adds none.

## Sessions and Sign-in

Pass a persistent session or the login is forgotten on the next request:

```php
$request = Kip\Http\Request::fromGlobals();
$app = new App($config, Kip\Cms\Site\Sessions::lazy($config, $request->secure));
Site::mount($app);
```

Set `cms.session_name` to give the cookie its own name. To let your own users into the admin, pass `admin` to `Site::mount`, a callable that takes the `Session` and returns the admin's email or `null`. The details are in `docs/security.md`.

## Settings From the Host

`base_url`, `name`, `language` and `timezone` can come from your app config under `cms`. They win over `content/settings.json`, which stays the fallback. See "Host app values win" in `docs/file-format.md`.
