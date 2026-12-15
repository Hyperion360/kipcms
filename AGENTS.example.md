# AGENTS.md (example for a KipCMS site)

Copy this file to the root of your site as `AGENTS.md`. It tells a coding agent how to work in a KipCMS site without breaking it. Edit it to match your site.

## What this site is

A KipCMS site. Markdown files under `content/` are the source of truth. The SQLite file `data/cms.sqlite` is a disposable index. Public pages are served from a page cache. There is no HTTP API: you write files, run a command, and read what it prints.

## Rules

- Edit files under `content/`. Never edit `data/cms.sqlite` by hand; delete it and run `php bin/kip cms:reindex` to rebuild it.
- After any content change, run `php bin/kip cms:reindex` and read its output. Fix every problem it reports before you finish. Each problem has a file, a line, a stable code, and a hint.
- A page needs a `title`, a `summary` of 1 to 160 characters, an `author` that exists under `content/authors/`, and a `published_at` date before it can go live.
- Start new files with `php bin/kip cms:new <post|page|docs> <slug>`. It writes a draft and never overwrites.
- Rename a slug or move a file freely: the old address redirects on its own.
- After changing a template, config, or route, run `php bin/kip cms:deploy`. Content writes clear the cache; code changes do not.
- Do not commit secrets, `data/`, or `*.sqlite` files.

## Layout

    content/settings.json        site settings (base_url is needed for absolute URLs)
    content/authors/<id>.md      one file per author; the file name is the id
    content/posts/YYYY-MM-DD-<slug>.md
    content/pages/<slug>.md
    content/docs/<section>/<slug>.md

## Commands

    php bin/kip cms:reindex      rebuild the index and print publish problems
    php bin/kip cms:validate     print every validation problem, exit 1 if any
    php bin/kip cms:deploy       reindex and clear the page cache (run at release)
    php bin/kip cms:build        write a static copy of the site to dist/

## Where to read more

- `docs/agent-quickstart.md`: build a site by writing files.
- `docs/file-format.md`: every frontmatter key and publish gate code.
- `docs/deployment.md`: hosting, the scheduler tick, and static export.
- `llms.txt`: the same map in one short file.

## Your own rules

Add your house style, branch and commit conventions, and anything an agent must never touch.
