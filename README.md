# KipCMS

A content management system where the content is files. Markdown pages with a short header are the source of truth. SQLite is an index you can delete and rebuild. Public pages are served from a cache that clears only what a change touches. It runs on ordinary PHP hosting, with no build step, no Node, and no database server.

KipCMS is built on the Kip framework, needs PHP 8.3 or newer, and has no runtime dependencies beyond `ext-pdo`.

## What You Get

- **Posts, pages, and a docs section.** Docs get a sidebar, previous and next links, a table of contents, and search, all as plain HTML.
- **Search engine basics written for you.** Every page gets a title, description, canonical link, Open Graph tags, and a JSON-LD block. The site gets a sitemap, an RSS feed, and `robots.txt`.
- **A publish gate.** A page cannot go live without a title, summary, author, and date. Problems come back with a file, a line, a stable code, and a hint.
- **Scheduling.** Set a future date and the page goes live on its own.
- **Redirects that write themselves.** Rename a slug or move a file and the old address redirects to the new one.
- **A writing room.** A server-rendered admin with no JavaScript: posts, pages, authors, media with alt text, settings, revision history, and a members list.
- **Agent-friendly authoring.** Everything the admin does can be done by writing files and running `php bin/kip cms:reindex`.
- **Two ways to deliver.** Render on demand from PHP, or run `php bin/kip cms:build` and upload static files to any host or S3-compatible bucket.
- **Opt-in analytics and a Search Console import.** Both are off until you turn them on.

## Try It

    git clone <this repository> kipcms
    cd kipcms/demo
    composer install
    php bin/kip cms:reindex
    printf '%s\n' a-long-password | php bin/kip user:create you@example.com --admin
    php -S 127.0.0.1:8080 -t public

Open `http://127.0.0.1:8080/`. The admin is at `/admin/cms`. The demo ships ten files in `demo/content/` that all pass the publish gate.

The demo installs the Kip framework release `v0.8.0` (`^0.8.0`) from its GitHub repository, and KipCMS itself is private, so Composer needs a GitHub token that can read it. To add KipCMS to your own Kip app instead, read `docs/integration.md`.

## Write Something

    php bin/kip cms:new post my-first-post

That writes `content/posts/<today>-my-first-post.md` as a draft. Fill it in, set `status: published`, and reindex.

    ---
    title: "My First Post"
    slug: my-first-post
    type: post
    status: published
    published_at: 2026-11-01T09:00:00Z
    author: danilo
    summary: One sentence that becomes the meta description.
    tags: [intro]
    ---
    Write the body in Markdown.

## Documentation

- [File format reference](docs/file-format.md): every frontmatter key, the settings file, and the publish gate codes.
- [Build a site without touching the UI](docs/agent-quickstart.md): the shortest path for scripts and coding agents.
- [Admin guide](docs/admin-guide.md): the writing room, screen by screen.
- [Deployment](docs/deployment.md): shared hosting, the tick, static export, and environment variables.
- [Security](docs/security.md): the threat model, guest endpoints, growth caps, and known limits.
- [Backup](docs/backup.md): what to back up and how to restore.
- [Why KipCMS](COMPARE.md): how it differs from other systems.
- [llms.txt](llms.txt): the file format reference in one machine-readable page.
- [Demo notes](demo/README.md): host requirements, performance numbers, Search Console, and static export flows.

## What KipCMS Does Not Do

No plugins, themes, or visual page builder. No comments, multiple languages, or multiple sites in one install. No HTTP API: the files and the command line are the interface. It never sends email, so the members list is a list. Redirects from addresses with a dot or a capital letter need a hook in the framework router and do not fire. Every public page is built from one database query, and the tick that publishes scheduled posts runs about once a minute. The Search Console import needs your own free credentials.

## Tests

    PATH="/opt/homebrew/bin:$PATH" composer check

runs static analysis and the test suite.

## License

MIT.
