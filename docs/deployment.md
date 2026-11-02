# Deployment

KipCMS runs two ways from the same files: as a PHP site that renders on demand, or as a folder of static files you upload anywhere. You can use both at once.

## What the Host Needs

- PHP 8.3 or newer with `pdo_sqlite`.
- A SQLite build with the FTS5 search module. The indexer checks, and if it is missing it stops with a `KIP_E_FTS5_MISSING` message that says what to ask your host for. See `demo/README.md`.
- A writable `data/` folder (the SQLite files) and a writable `public/media/` folder (uploads). If you use the admin, `content/` must be writable too, because saves write Markdown files there.
- Nothing else. There is no build step, no Node, and no database server.

## Shared Hosting

1. Upload the demo app, including `vendor/`. Install it on your own machine first with `composer install` and upload the result if the host has no Composer.
2. Point the domain's document root at `public/`. Keep `app/`, `content/`, `data/`, and `bin/` outside the web root.
3. Send every request that is not an existing file to `public/index.php`. On Apache, a `.htaccess` file in `public/` does it:

        RewriteEngine On
        RewriteCond %{REQUEST_FILENAME} !-f
        RewriteRule ^ index.php [L]

   On nginx, use `try_files $uri /index.php$is_args$args;`.
4. Set `base_url` in `content/settings.json` to the live address, or in your app config under `cms` (the app config wins).
5. Run `php bin/kip cms:reindex` once, then create an admin with `printf '%s\n' "$PASSWORD" | php bin/kip user:create you@example.com --admin`. Pipe the password in rather than typing it as an argument, which would leave it in the shell history and the process list.

Pages are cached in a separate SQLite file and served as ETag-aware responses. Publishing or editing a page clears only the cached pages it affects.

## The Tick

Scheduled posts, edits made outside the admin, and cache clearing are handled by the tick. The live site runs it itself, at most once a minute, before it answers a request. A scheduled post therefore goes live up to a minute after its time when there are visitors, and at the next visit when there are none. To publish on time with no visitors, add a cron line that runs it every minute:

    * * * * * cd /path/to/site && php bin/kip cms:tick

If a file cannot be read (for example broken front matter), the tick skips it, keeps its old index row, prints the file and the reason on STDERR, and exits 1, so a cron mailer shows it. The live site writes the same message to the PHP error log. The tick retries and reports it every minute until the file is fixed or deleted. Other files still publish on time.

`php bin/kip schedule:run` runs the entries in `app/schedule.php` that are due. The demo ships an every-minute tick entry and the nightly Search Console import at 03:30. With that one cron line (`* * * * * cd /path/to/site && php bin/kip schedule:run`) you do not need the separate `cms:tick` line. See `demo/README.md`.

Two more commands help before a deploy. `php bin/kip cms:validate` rebuilds the index, prints every validation problem with its file, line and code, and exits 1 if there are any. `php bin/kip cms:sitemap` prints how many URLs `sitemap.xml` lists and clears the cached pages so the next request rebuilds it.

Search result pages are never page-cached. They carry `X-Robots-Tag: noindex`, which the cache refuses to store, so a flood of distinct queries cannot push real pages out.

## Environment Variables

| Variable | Purpose |
|---|---|
| `KIP_DATA_DIR` | Where the SQLite files live. Default: `data/` beside `config.php`. |
| `KIP_CONTENT_DIR` | Where the Markdown tree lives. Default: `content/`. |
| `KIP_MEDIA_DIR` | Where `/media/` maps to. Default: `public/media/`. |
| `KIP_ENV` | Defaults to `prod`. |
| `KIP_TRUSTED_PROXY` | Set when a proxy in front of PHP supplies the visitor's address. |
| `KIP_GSC_CREDENTIALS`, `KIP_GSC_SITE` | The Search Console import. |
| `KIP_ORIGIN`, `KIP_S3_ACCESS_KEY_ID`, `KIP_S3_SECRET_ACCESS_KEY` | Static export. |

Lock files (the tick, and the lock that serializes saves) are runtime state and never go in `content/`. They live in the runtime directory: the `runtime_dir` key in the app config, or the data directory when it is not set. Point `runtime_dir` somewhere writable and local (not a network share) when the data directory sits on one.

## Purging a CDN in Front

KipCMS purges its own page cache on every write. If a CDN or reverse proxy sits in front of the live site, it needs a signal too. Each successful admin write (a save, publish, unpublish, restore, settings change, media upload, author change) answers with the header `X-Kip-Cache-Invalidate: /*`. Configure the proxy to purge on that header, or purge on every non-GET request to `/admin/cms`. The value is always the wildcard, because any write can change any page (a settings change touches every page, and a slug change touches listings and redirects). Redirects written by the indexer, the tick or `cms:redirect` happen outside a web request and carry no header, so purge after running those from a script.

## Static Export

    php bin/kip cms:build

writes every public page, the sitemap, the feed, `robots.txt`, a `404.html`, a `search-index.json`, a `_redirects` file, and a `_headers` file to `dist/`. It reads the same index and runs the same controllers as the live site, and a test checks that the output matches the live render byte for byte, apart from form targets that a static host cannot serve. Upload `dist/` with rsync, or send it straight to an S3-compatible bucket such as Cloudflare R2 with `--s3-bucket` and `--s3-endpoint`. Both flows, the flags, and the form caveats are written up in `demo/README.md`. `--prune` deletes files the build no longer produces, but only in an empty directory or one an earlier build marked with `.kip-build`, and on S3 only under a `--s3-prefix`. Hosting files such as `.git`, `.well-known`, `CNAME`, `.nojekyll` and `.htaccess` are kept, and `--prune-keep=PATH` protects more.

The admin never ships static. Keep the PHP site somewhere private for writing, and publish the export.

## Updating

Pull the new code, run `composer install`, and run `php bin/kip cms:deploy`. The index is disposable, so a format change never needs a migration of your content.

`cms:deploy` is the one command for a deploy script. It rebuilds the index and then clears the whole page cache, because a changed template, config value or route map alters pages that no content write touched (`cms:reindex` clears only the cache for content tables). Add `--validate` to make content problems fail the run as well:

    composer install --no-dev --optimize-autoloader && php bin/kip cms:deploy --validate || exit 1

It exits 0 when everything indexed (and, with `--validate`, nothing was flagged), 1 when a file could not be indexed or validation found problems, and 2 for an unknown flag. Messages go to STDOUT and STDERR, one line per problem with file, line, code and hint.

## Known Limits

- Each public page is built from one database query.
- The tick runs about once a minute.
- The Search Console import needs the owner's own credentials and has been tested against recorded responses, not a live account.
