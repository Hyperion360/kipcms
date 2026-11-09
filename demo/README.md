# Demo site notes

## Host requirements

KipCMS needs PHP 8.3 or newer with `pdo_sqlite`, and a SQLite build that includes the FTS5 full-text search module. Most current PHP 8 builds have it, but shared hosts link varying builds, so the indexer checks before it builds anything. Without FTS5, `php bin/kip cms:reindex` and the first page load stop with:

    KIP_E_FTS5_MISSING: this PHP/SQLite build has no FTS5 full-text search module (...). Ask your host to enable SQLite FTS5 (most current PHP 8 builds have it; on a VPS use a PHP package built with a recent libsqlite3), or switch to a host that does. KipCMS cannot build its search index without it.

Check a host in one line: `php -r '(new PDO("sqlite::memory:"))->exec("CREATE VIRTUAL TABLE t USING fts5(a)");'` prints nothing when FTS5 is there.

## Seed content

`content/` is a small site that passes the publish gate with zero problems: three posts, two pages, a four-page docs section, one author and settings with a `base_url`. One post is scheduled for 2031-01-01. A scheduled post fails the gate once its date is in the past, so the date sits years out; move it when you fork the demo. `tests/DemoSmokeTest.php` runs the whole tree through the kernel and fails if any file stops validating.

Start a new file with `php bin/kip cms:new <post|page|docs> <slug>` (docs pages also take `--section=name`). It writes a draft with every optional key as a comment, and refuses to overwrite an existing file.

## One thousand posts, manual performance check

This is a manual check, not part of the test suite. It builds a thousand-post tree in a temporary directory, so nothing is committed.

1. Generate the tree: one author file, a `settings.json` with `base_url` set to `http://127.0.0.1:8080`, and a thousand posts in `posts/`, each published, with a summary and two tags.
2. Point the CLI at it with `KIP_DATA_DIR` and `KIP_CONTENT_DIR`, and time `php bin/kip cms:reindex` from an empty data directory.
3. Serve it with `php -S 127.0.0.1:8080 -t public` using the same environment, then request each page twice with `curl` and read the `X-Kip-Cache` header (MISS, then HIT).
4. Add one post file, run `php bin/kip cms:tick`, and request the home page, the new post, its tag page and an old post again.
5. Run `ab -n 500 -c 1` against one cached post and the home page.

Measured on 2026-11-01, on an Apple M3 Max laptop with 64 GB of RAM and a local SSD, PHP 8.4.8, with PHP's built-in single-threaded server (one worker, no opcache tuning, no web server in front):

| Step | Result |
|---|---|
| `cms:reindex`, 1,001 files, empty database | 0.47 s and 0.44 s (two runs); 0.38 s and 0.39 s on a repeat run after the later fixes |
| First request after the reindex (home page, MISS) | 44 ms |
| Later cold renders (a post, a tag page, `/blog`, a search) | 4 to 6 ms each |
| Cached response (HIT) | 3 to 5 ms |
| `cms:build` to a local folder, same tree (1,524 files, empty folder) | 1.5 s |
| `cms:tick` after adding one post | 0.09 s, one changed file scanned, cache purged |
| First requests after that tick (home, new post, tag, old post) | 4 to 5 ms each (MISS), then HIT |
| `ab -n 500 -c 1`, cached post and home page | about 365 and 377 requests per second |

Read these as a floor on a fast machine, not a promise for yours. A shared host with a slower disk and a warm opcache will differ in both directions. The 44 ms first request is slower than the rest because it also pays the once-a-minute tick, which checks every content file's modification time. After a publish, the next visitor to each affected page pays a cold render and everyone after gets the cached copy. Run the five steps on your own host before you rely on any of this.

## Search Console import

The nightly import pulls page and query numbers from Google Search Console into the local database and feeds the admin screen at `/admin/cms/performance`. It is optional and costs nothing: a Search Console property and a service account are free.

1. In Google Cloud, create a project, enable the Search Console API, and create a service account. Download its JSON key and keep it outside the repository.
2. In Search Console, open Settings, Users and permissions, and add the service account's email address as a Restricted user.
3. Set two environment variables for the CLI: `KIP_GSC_CREDENTIALS` (path to the JSON key) and `KIP_GSC_SITE` (the property exactly as Search Console lists it, such as `https://example.com/` or `sc-domain:example.com`).
4. Run `php bin/kip cms:gsc:fetch` once. With no date it fetches yesterday, or catches up from the last stored date (at most seven days). `--date=YYYY-MM-DD` fetches one day. Running a date again replaces it, so repeats never double count.
5. For the nightly run, add one system cron line: `* * * * * cd /path/to/site && php bin/kip schedule:run`. `app/schedule.php` has an every-minute tick (so this one line also publishes scheduled posts) and the nightly Search Console import at 03:30.

Signing the Google sign-in assertion needs PHP's `openssl` extension, and fetching needs `allow_url_fopen`. If either is missing the command stops and says so. A failed run exits non-zero, and the admin screen shows the error next to the date of the last good snapshot.

## Acting on a kill signal

When a page keeps appearing under Decliners and has no reason to exist, remove or merge it, then send its old address to the best replacement:

    php bin/kip cms:redirect /old-address /new-address --reason=kill-signal

Redirects are permanent (301) by default and the page cache is cleared for you. They work for old addresses with a dot or a capital letter too, such as `/old.html` or `/About`, and only for GET and HEAD requests.

## Static export

`php bin/kip cms:build` renders every public page to flat files, so the site can be served without PHP. It reads the same index and runs the same controllers as the live site, in one process with no HTTP calls. The live PHP site keeps working exactly as before; the build is an extra way to publish.

What lands in the output: a directory with an `index.html` for every page, post, docs page, tag, author and listing page (`blog/page/2/index.html`), plus `sitemap.xml`, `rss.xml`, `robots.txt`, a flat `404.html`, `search-index.json`, a `_redirects` file built from the redirects table, a `_headers` file, and every file in `public/` except PHP files and dotfiles (uploads in `public/media/` ride along). A static file in `public/` wins over a generated page at the same path, and the build says so.

One thing differs from the live render, because a static host cannot do what PHP does: when you set an origin, the members and search forms point at your PHP site. Everything else is byte-for-byte what the live site answers, and the test suite checks that. Pagination needs no special case: listing pages are real paths (`/page/2`, `/blog/page/2`, `/tag/name/page/2`, `/author/id/page/2`), so the live site and the export link to the same addresses. The old `?page=2` form still works on the live site and answers with a 301 to the path form. An author with no published posts gets no exported page.

Before it renders anything the build checks that no two routes would write the same file (a page with the slug `blog` and the blog listing, for example) and stops with both names if they would. A repeat build is cheap: a file the destination already holds with the same bytes is skipped and left untouched.

### Self-hosting: build, then rsync to the docroot

    php bin/kip cms:reindex
    php bin/kip cms:build --out=dist --origin=https://admin.example.com
    rsync -a --delete dist/ user@host:/var/www/example.com/

`--out` defaults to `dist/` next to `app/`. `rsync --delete` removes pages you have since unpublished from the server; the build itself only deletes inside `dist/`, and only when you pass `--prune` (see below). Without `--origin` the forms keep their relative addresses, which is right when the static files and the PHP site share one domain.

Scheduled posts go live when `cms:tick` runs, so on a cron the order is `php bin/kip cms:tick`, then `cms:build`, then the rsync.

### Pruning Stale Files

By default a build only adds and updates files. Pass `--prune` to also delete every file in the destination that this build did not produce, such as the page of a post you have since unpublished. It works for a local directory and for an S3-compatible bucket (a list request, then batched delete requests). A build that produced no files refuses to prune.

A prune is guarded so a wrong `--out` cannot wipe a folder you care about:

- A local prune runs only when the destination is empty or missing, or holds the `.kip-build` marker file that every real build writes. Run one build without `--prune` first to claim an existing directory you own. Otherwise it refuses and deletes nothing. The marker is never deleted. It is a plain dotfile in `dist/`, so add `--exclude=.kip-build` to your rsync if you do not want it on the server.
- A local prune always leaves the top-level `.git`, `.well-known`, `CNAME`, `.nojekyll` and `.htaccess` alone. Add more with `--prune-keep=PATH`, once per path. A path is relative to `--out` and covers everything under it when it is a directory.
- It never follows a symlink out of `--out` (a symlink is removed as a link, its target is untouched).
- An S3 prune refuses without a non-empty `--s3-prefix`, and then lists and deletes only under that prefix. There is no marker object on S3.

Everything else under the destination goes, including files you added by hand. `--dry-run` renders the site, writes nothing, deletes nothing, and prints the files `--prune` would remove, then the items it would keep on purpose:

    php bin/kip cms:build --out=dist --dry-run --prune-keep=ads.txt
    php bin/kip cms:build --out=dist --prune --prune-keep=ads.txt

### Cloudflare R2 with Pages

R2 is Cloudflare's S3-compatible storage. Creating a bucket and an API token is free within R2's free tier; check Cloudflare's current limits before relying on that.

1. Create a bucket, then an API token with Object Read and Write on that bucket. Note the access key id, the secret and your account id.
2. Put the credentials in the environment. They are never read from the command line or a config file:

        export KIP_S3_ACCESS_KEY_ID=...
        export KIP_S3_SECRET_ACCESS_KEY=...

3. Build and upload:

        php bin/kip cms:build \
          --s3-bucket=my-site \
          --s3-endpoint=https://ACCOUNT_ID.r2.cloudflarestorage.com \
          --origin=https://admin.example.com

   The client signs requests itself (AWS Signature Version 4, no libraries), so any S3-compatible store works: add `--s3-region=...` where the store needs a real region (the default is `us-east-1`, which R2 accepts), `--s3-prefix=site/` to publish under a folder, and `--s3-virtual-host` for stores that want `bucket.endpoint` addressing, such as AWS S3. Each file is sent with its content type and a cache-control value: HTML and feeds for five minutes, assets for a day, fingerprinted assets (a name like `app.3f9a1c2b.css`) for a year as `immutable`.
4. Serve the bucket. Either attach a custom domain to the bucket in the R2 settings, or point a Pages project at it. Pages reads the `_redirects` and `_headers` files from the output, so redirects and the immutable caching work there. Plain S3 website hosting ignores both files, so on AWS set the equivalent redirect rules on the bucket by hand.

Uploads skip anything unchanged: the build asks the store for each object's ETag first and only sends files whose bytes or headers differ.

### Hosts without a redirects file

`_redirects` works on Cloudflare Pages and Netlify. On a host that ignores it, add `--alias-pages` to the build. Each stored redirect then also becomes a small HTML page at the old address with a meta refresh, a canonical link to the new address, a `noindex` hint and a plain link. It is a fallback: browsers follow it, but it answers 200, not 301, so search engines see a soft redirect. A redirect whose old address is a live page, a file already in the output, or not a plain file path is skipped with a note.

### Client-side search

Add `--client-search` and the static `/search` page gets one small script, `kip-search.js`, that reads `search-index.json` in the browser and lists matches for `?q=`. This is the one exception to the no-script default, and it is opt-in and static only: the live site never serves it. The script builds results with `textContent`, so nothing from the index is parsed as markup. Without JavaScript the page shows a plain link to `search-without-javascript.html`, which explains the form and points at the blog.

### Faster builds on big sites

Add `--jobs=N` (or `--jobs=auto`, which uses your CPU cores up to four) and the build renders pages in N separate PHP processes. Each worker opens its own app and database connection, renders every Nth page, and hands the result back; the parent then writes the files exactly as before. The output is byte for byte what a single-process build writes. It costs nothing to install, but it needs `proc_open`; where a host disables it, the build says so and runs in one process. On a test site of 5,000 posts, four workers cut the build from about eight seconds to under four. Starting workers takes a moment, so leave it off for small sites.

### Forms in static mode

Search works without JavaScript by submitting to the origin, and `search-index.json` holds every public page's title, summary and the start of its text for a client-side search script to read. The members form posts to `--origin` too (or set `KIP_ORIGIN`, or `static_origin` in `config.php`).

The framework refuses cross-site form posts by default, and a browser on the static domain sends exactly that, so a signup from the static copy gets a 403 from `/members/join`. You have two ways to let it through:

1. Set `'members_cross_site' => true` in `config.php` on the PHP site. That registers one more route, `/members/join-from-static`, and `cms:build --origin` points the static form at it instead. Only that route skips the same-origin check. A guest signup carries no cookies or login to ride, so the check protects nothing there, and the route keeps the `members` rate limit (the whole `/members` prefix shares one bucket), the daily signup cap and the email validation. The cost is that anyone, from any site, can post to it. Spam is the worst case, and the rate limit and the cap bound it.
2. Leave the setting off and route `/members/join` on the static domain to the origin (a Cloudflare Worker route or a proxy rule), leave `--origin` unset for the members form, and the browser posts same-origin. The browser then sends its own cookies and headers to the proxy, which should forward them unchanged so the rate limit still sees the visitor's address (set `KIP_TRUSTED_PROXY` when the proxy supplies it).

Pick one. The admin never ships static.
