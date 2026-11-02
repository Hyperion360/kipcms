# Admin Guide

The admin is a plain server-rendered writing room at `/admin/cms`. It has no JavaScript. Everything it saves lands in a Markdown file first, and the index follows. You can edit the same files by hand or from a script at any time.

## Sign In

Create the first account on the command line, then sign in at `/auth/login`:

    printf '%s\n' a-long-password | php bin/kip user:create you@example.com --admin

The password needs at least eight characters. Only accounts created with `--admin` can open the admin. Anyone else who visits `/admin/cms` is sent to the login page, and a visitor with no login at all gets a plain 404, so the admin does not advertise itself. Every form carries a token that is checked on save.

## Posts

The posts list filters by status (All, Draft, Scheduled, Published) and shows the newest first. The editor has:

- Title, summary, tags, and author fields, plus the address (slug). The slug follows the title until you edit it by hand.
- Save, which writes the file without publishing.
- Publish now, which runs the publish gate and refuses with a list of fixes when something is missing.
- Schedule, which takes a future time in the site's timezone. The post stays hidden until then and goes live on its own when the tick runs after that time (see the deployment guide).
- Unpublish to draft, which takes a post offline without deleting it.

Pages and docs pages live under Content, with the same actions. A docs page also takes a section and an order.

## When Two People Edit at Once

If the file changed on disk after you opened it, perhaps from a script or another browser tab, saving does not overwrite it. You see a conflict screen with both versions, and you choose whether to overwrite. Whatever gets replaced is kept in history first. A double click on Save is not a conflict.

## History

Each file keeps its last twenty-five saved versions, tagged by why they were taken: save, publish, restore, overwrite, or delete. Open History from the editor to read an earlier version and restore it. Restoring is itself saved, so you can undo it. If you restore a version that was scheduled and its time has since passed, it comes back as published, the same as the tick would have made it.

## Authors

Authors are files under `content/authors/`. The Authors screen creates, edits, and deletes them. Each author gets a page at `/author/<id>` and a byline on their posts.

## Media

Upload JPEG, PNG, GIF, or WebP images and PDFs at Media. Every file needs alt text of up to 300 characters, because that text is what search engines and screen readers see. Files are stored under `public/media/YYYY/MM/`. Reference one from `og_image` by its `media/...` path.

## Settings

Site name, description, base URL, publisher type and name, timezone, logo, profile links, and the analytics switch. They are saved to `content/settings.json`. Set the base URL first: the sitemap, canonical links, and structured data need a full address.

## Members

The signup form at `/members/join` collects email addresses and nothing else. The Members screen lists them and exports a CSV. KipCMS never sends email, so what you do with the list is up to you.

## Content Performance

The Performance screen compares search clicks over the last twenty-eight days with the twenty-eight before, for published pages, and lists movers and decliners. It can be filtered by how a page was made (`content_creation_method`), its series, or a tag. The data comes from the Search Console import, which needs your own free Search Console property and service account. Until you set that up, the screen is empty. Setup steps are in `demo/README.md`.

## Analytics

Off by default. Turn on `analytics` in Settings and each page includes one small script that reports page views to `/cms/events`, with a limit on how many events one address can send. It is the only script KipCMS can add to a page. Events older than 180 days are deleted when the tick runs.
