# Build a Site Without Touching the UI

Everything a person does in the admin can be done by writing files and running two commands. This guide is the shortest path for a script or a coding agent. There is no HTTP API. The files and the command line are the interface.

## Set Up

    cd demo
    composer install
    php bin/kip cms:reindex
    php -S 127.0.0.1:8080 -t public

The demo reads and writes `data/` (the SQLite index) and `content/` (your files). Set `KIP_DATA_DIR` and `KIP_CONTENT_DIR` to point somewhere else.

## The Loop

1. Write or scaffold a file under `content/`.
2. Run `php bin/kip cms:reindex`.
3. Read what it prints. Each problem names the file, the line, a stable code, and a hint.
4. Fix the file and repeat until it prints nothing but the summary.

A clean run looks like this:

    Indexed 10 files, 0 errors, page cache purged.

A problem looks like this, one per line:

    posts/2026-10-31-thin.md KIP_E_SUMMARY_REQUIRED summary: summary is missing (hint: ...)

Publish-gate problems do not change the exit status. A file that fails the gate is still indexed, and drafts are always allowed, so read the printed list rather than the exit code. Indexing errors are different: a header that does not parse, or a `type` or `status` outside the allowed values, is reported with its file and the file is left out of the index, and the command exits non-zero.

## Start From a Skeleton

    php bin/kip cms:new post my-first-post
    php bin/kip cms:new page pricing
    php bin/kip cms:new docs install --section=guide

Each command writes a draft with a header that parses, lists every optional key as a comment, and refuses to overwrite an existing file. A post lands at `content/posts/<today>-<slug>.md`, a page at `content/pages/<slug>.md`, and a docs page at `content/docs/<section>/<slug>.md` with the next free `docs.order`. Edit the file, set `status: published`, and reindex.

## Publish and Schedule

Set `status: published` and a `published_at` that is not in the future. To hold a file back, set `status: scheduled` and a future `published_at`. A scheduled file goes live when `php bin/kip cms:tick` runs after that time. The live site also runs the tick itself, at most once a minute, before it answers a request.

For a bulk drop, stagger the dates across days and use `scheduled` instead of publishing hundreds of pages at once.

A scheduled file whose date has passed without a tick fails the gate with `KIP_E_PUBLISHED_AT_PAST`. Run `cms:tick` and it flips to published.

## Authors, Images, and Settings

- Create `content/authors/<id>.md` with a `name` before you reference it from `author`.
- `og_image` must be a path already in the media library, which is filled by uploading in the admin. Until then, leave `og_image` out. The page still gets full SEO tags.
- Set `base_url` in `content/settings.json` before you rely on canonical links, the sitemap, or JSON-LD.

## Docs Sites

Write files with `type: docs`, `docs.section`, and a whole-number `docs.order`, then reindex. The sidebar, previous and next links, table of contents, and `/docs/search` follow from the files. See the [file format reference](file-format.md).

## Redirects and Cleanup

    php bin/kip cms:redirect /old-address /new-address --reason=moved

To retire a page without a replacement, set `status: draft` or delete the file, then reindex. Deleted files drop out of the index and the page cache.

## Editing Rules That Save Time

- Keep `summary` between 1 and 160 characters. It is the most common reason a file fails the gate.
- Use only lowercase letters, digits, and hyphens in slugs and tags.
- Dates are text: `2026-10-28T09:00:00Z`, with a `T` and a `Z` or an offset.
- Quote any title that contains a colon or a hash.
- One nesting level only. Put `docs:` values on indented lines under it and nothing deeper.

## Check the Result

    curl -s http://127.0.0.1:8080/sitemap.xml
    curl -s http://127.0.0.1:8080/blog/my-first-post | head -40

Published pages appear in the sitemap and the feed at `/rss.xml`. Drafts, scheduled files, and `noindex` pages do not.

## Limits to Know

- Redirects from addresses with a dot or a capital letter need a hook in the framework router and will not fire.
- Each public page is built from one database query.
- The tick runs about once a minute, and only when something asks for a page, so a scheduled post can go live late on a quiet site. A cron line running `cms:tick` every minute fixes that.
- The Search Console import needs the site owner's own credentials. See `demo/README.md`.
