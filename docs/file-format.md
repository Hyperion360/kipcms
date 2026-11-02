# File Format Reference

Every page on a KipCMS site is one Markdown file with a short header, called frontmatter. This page lists every key the code reads. Files are the source of truth. The SQLite database is an index built from them, and `php bin/kip cms:reindex` rebuilds it at any time.

## Where Files Live

    content/
      settings.json         site-wide settings
      authors/danilo.md     one file per author
      posts/2026-10-27-hello.md
      pages/about.md
      docs/guide/01-start.md

The folders are a convention. What decides how a file is treated is its `type` key, not its folder. The indexer reads every `.md` file under `content/` except dotfiles. A file under `authors/` is an author. Anything else is a post, a page, or a docs page.

## A Complete Example

    ---
    title: "Why Files Come First"
    slug: files-first
    type: post
    status: published
    published_at: 2026-10-28T09:00:00Z
    author: danilo
    summary: Markdown files are the source of truth, and the database is an index you can delete.
    tags: [intro, architecture]
    ---
    The body is Markdown.

## Frontmatter Keys

| Key | Type | Notes |
|---|---|---|
| `title` | string | Required to publish. Up to 160 characters. |
| `slug` | string | Lowercase letters, digits, and hyphens. If missing, it comes from the title, then from the file name without its date prefix. |
| `type` | `post`, `page`, `docs` | Defaults to `post`. |
| `status` | `draft`, `scheduled`, `published` | Only `published` files are public. |
| `published_at` | ISO 8601 date or datetime | Required to publish. A scheduled file needs a date in the future. A date alone (`2026-10-28`) means midnight UTC. A time must carry an offset (`Z` or `-05:00`); a time without one is rejected with `KIP_E_PUBLISHED_AT_TIMEZONE`, because it would silently be read as UTC. |
| `updated_at` | ISO 8601 | Set by the admin when it saves. Used as `dateModified` and the sitemap `lastmod`. Falls back to `published_at`. |
| `author` | string | Required to publish. Must match a file in `authors/` (the file name without `.md`). |
| `summary` | string | Required to publish. 1 to 160 characters. It becomes the meta description. |
| `tags` | list of slugs | Up to eight, no duplicates, each lowercase letters, digits, and hyphens. |
| `series` | string | Kept with the page. |
| `content_creation_method` | `written`, `programmatic`, `hybrid` | Used to filter the analytics and the Content Performance screen. |
| `search_term_targets` | list | The queries this page is written to win. Strings only; matched case-insensitively. The Content Performance screen lists each one with the site's Search Console clicks, impressions and position for it, and `cms:validate` notes any term Search Console has never reported. Query data is site-wide, so it is not per page. |
| `canonical` | absolute URL | Overrides the canonical link. Must start with `http://` or `https://`. |
| `aliases` | list of paths | Old addresses that should redirect to this page. |
| `noindex` | `true` or `false` | Adds a robots `noindex` tag and leaves the page out of the sitemap and the feed. |
| `og_image` | media path | Such as `media/2026/10/banner.jpg`. The file must be in the media library when you publish. |
| `schema_type` | schema.org type | Overrides the JSON-LD type, such as `NewsArticle`. A capitalized word of letters only. The default is `BlogPosting` for posts, `WebPage` for pages, and `TechArticle` for docs. |
| `word_count` | integer | Optional override. The analytics count the words themselves when it is missing. |
| `docs` | map | Docs pages only. See below. |

Unknown keys are kept as written. The indexer never drops a key it does not know, so your own notes in a header survive.

## Docs Pages

A docs page sets `type: docs` and a `docs` map:

    docs:
      section: guide
      order: 2

`section` and `order` are both required, and `order` must be a whole number. The sidebar lists sections by their lowest `order`, and pages inside a section by `order`, with ties broken by slug. Pages without an `order` sort below the ones that have one. The sidebar is plain HTML with `<details>` for groups, so it works without JavaScript.

| Key | Effect |
|---|---|
| `docs.toc` | `false` hides the table of contents. `"h2"` or `"h2-h4"` sets its depth. The default is `h2-h3`. |
| `docs.prev`, `docs.next` | `false` removes the link. A string replaces its label. |
| `docs.prev_link`, `docs.prev_label` | Make a previous link to any site path or `http(s)` address. The label defaults to the link. Wins over `docs.prev`. |
| `docs.next_link`, `docs.next_label` | The same for the next link. |

By default the previous and next links follow the sidebar order and cross section boundaries.

## Authors

An author file needs no `type`. The file name is the author id.

    ---
    name: Danilo
    bio: Builds Kip.
    url: https://example.com/about
    avatar: media/2026/10/danilo.jpg
    same_as: [https://github.com/example]
    ---

All keys are optional except that a name is needed for the byline to appear. `same_as` is added to the author's JSON-LD.

## Settings

`content/settings.json` holds site-wide values. The admin edits the same file.

| Key | Notes |
|---|---|
| `name` | Site name, up to 120 characters. |
| `description` | Up to 300 characters. |
| `base_url` | Full address such as `https://example.com`. Needed for absolute links, canonical links, the sitemap, and JSON-LD. Without it only the tags that do not need a full address are written. |
| `org_type` | `Organization` or `Person`. The publisher in JSON-LD. |
| `org_name` | Publisher name. |
| `timezone` | A timezone name. Defaults to UTC. Sitemap and feed dates use it. |
| `language` | A language tag such as `en` or `fr-CA`. Goes on the `lang` attribute of every public page. Defaults to `en`. |
| `logo` | An absolute http(s) image URL. It becomes the `logo` of the site's Organization in the JSON-LD (or `image` when the publisher type is Person). |
| `same_as` | A list of profile links, up to 20. They become `sameAs` on the publisher in the JSON-LD. Entries that are not absolute http(s) URLs are ignored. |
| `analytics` | `true` turns on the one opt-in script. Absent or false means no script at all. |

### Host app values win

An app that mounts KipCMS can set `base_url`, `name`, `language` and `timezone` in its own config under the `cms` key. The order is:

1. The app config (`$config['cms']['base_url']` and friends), when the value is a non-empty string.
2. `content/settings.json`.
3. The built-in default.

The web app, `bin/kip`, the tick and the sitemap command all build their settings from the same config, so they agree. A host value is part of the page-cache fingerprint: change it and the next tick or `cms:deploy` clears the cache. The admin settings page tells you which keys the host is overriding, since saving them there has no effect until the host stops setting them.

## Body Markdown

The body is a CommonMark subset: paragraphs, headings, lists, links, emphasis, blockquotes, code, fenced code, images, rules, line breaks, and pipe tables. Anything else is not rendered as markup. Raw HTML is shown as text, never run. Links may use `http`, `https`, `mailto`, or a site path. Images must be a media path from the library or a small embedded `data:` image.

### Tables

A table is a header row, a delimiter row, and any number of body rows. The delimiter row sets each column's alignment with colons:

    | Plan | Seats | Price |
    | :--- | :---: | ----: |
    | Free | 1 | $0 |
    | Team | 10 | $20 |

- Leading and trailing pipes are optional. The header and the delimiter row must have the same number of columns, or the lines stay a paragraph.
- A short body row is padded with empty cells, and extra cells are dropped.
- Cells take inline Markdown (emphasis, links, code, images). A literal pipe in a cell is written `\|`, even inside backticks.
- Alignment becomes a class on each cell (`align-left`, `align-center`, `align-right`), never an inline style, and the table sits in a `table-wrap` box that scrolls sideways on narrow screens. Style them in your own sheet or use the default theme (see `docs/design.md`).
- The table ends at a blank line or the next block. Cells are always escaped, so raw HTML in a cell is shown as text.
- Search indexes the cell text.

## Reserved Slugs

A page cannot use these slugs, because they belong to routes: `blog`, `tag`, `author`, `docs`, `search`, `admin`, `sitemap.xml`, `rss.xml`, `robots.txt`.

## Frontmatter Grammar

The parser accepts a small, strict part of YAML so mistakes are reported with a file and line instead of guessed at.

- One `key: value` per line, with a space after the colon.
- Values can be plain or quoted text, numbers, `true`, `false`, or `null`. Dates stay as text.
- Short lists go inline: `tags: [a, b]`.
- One level of nesting is allowed: a block list of plain values, or a map such as `docs:` whose values are plain or inline lists.
- Deeper nesting, multi-line text blocks, anchors, aliases, tags, and inline maps are rejected.
- Tabs in indentation and duplicate keys are rejected.
- A line starting with `#` is a comment.

## What the Publish Gate Checks

When a file is published, a gate checks it. Reindexing runs the same checks and prints each problem with the file, line, a stable code, and a hint. It does not block indexing. Drafts are exempt from the rules about title, summary, author, image, and date, so a half-written file always saves.

| Code | Meaning |
|---|---|
| `KIP_E_TYPE_INVALID`, `KIP_E_STATUS_INVALID` | `type` or `status` is not one of the allowed values. |
| `KIP_E_TITLE_REQUIRED`, `KIP_E_TITLE_LENGTH` | Missing title, or over 160 characters. |
| `KIP_E_SLUG_FORMAT`, `KIP_E_SLUG_REQUIRED`, `KIP_E_SLUG_RESERVED`, `KIP_E_SLUG_COLLISION` | A bad, missing, reserved, or duplicate slug. |
| `KIP_E_PUBLISHED_AT_REQUIRED`, `KIP_E_PUBLISHED_AT_FORMAT`, `KIP_E_PUBLISHED_AT_PAST` | Missing date, a date that is not ISO 8601, or a scheduled file whose date has passed. |
| `KIP_E_PUBLISHED_AT_TIMEZONE` | A date with a clock time but no offset. Add `Z` for UTC or an offset such as `-05:00`. |
| `KIP_E_SUMMARY_REQUIRED`, `KIP_E_SUMMARY_LENGTH` | Missing summary, or over 160 characters. |
| `KIP_E_AUTHOR_REQUIRED`, `KIP_E_AUTHOR_UNKNOWN` | No author, or no matching file in `authors/`. |
| `KIP_E_TAG_FORMAT`, `KIP_E_TAG_DUPLICATE`, `KIP_E_TAGS_MAX` | A bad or repeated tag, or more than eight. |
| `KIP_E_OG_IMAGE_MISSING` | `og_image` is not in the media library. |
| `KIP_E_DOCS_SECTION_REQUIRED`, `KIP_E_DOCS_ORDER_REQUIRED` | A docs page without `docs.section`, or without a whole-number `docs.order`. |
| `KIP_E_DOCS_SECTION_FORMAT` | `docs.section` is not one URL segment. Use lowercase `a-z`, `0-9`, and single hyphens or underscores between words: `guide`, `getting-started`. No spaces, capitals, or slashes. |
| `KIP_E_CANONICAL_URL` | `canonical` is not an absolute `http(s)` address. |
| `KIP_E_NOINDEX_TYPE`, `KIP_E_FIELD_TYPE` | `noindex` is not true or false, or a key has the wrong kind of value. |

When two files claim the same slug, the one whose path sorts first wins and the other is left out of the index and reported.

## Renames and Redirects

If you rename a post's slug or move a file, the indexer records a redirect from the old address to the new one. List old addresses yourself with `aliases`, or add one from the command line with `php bin/kip cms:redirect /old /new`. Redirects are permanent (301) by default. Addresses that contain a dot or a capital letter cannot redirect, because the framework router answers 404 before any lookup. The command prints a note when you try.

When a file moves and its slug changes in the same step, the indexer can only link the new file to the old one if something stays the same. It tries, in order: identical file bytes, the same `id` key in the front matter (any short string you choose and never change), then an identical body of at least 40 characters. If two vanished files share a key, or the match is not unique, it records no redirect rather than guess, so add `aliases` or run `cms:redirect` for those. Give a post an `id` if you expect to rename and rewrite it in one go.

If two files claim one slug, the earlier path wins and the other stays out of the index. When the winner is deleted or takes another slug, the other file is indexed right away, in the admin and on the next tick.
