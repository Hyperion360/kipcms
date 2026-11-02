# Design

KipCMS looks like the other Kip products on purpose. The default public theme uses the same design tokens as the Kiption reader, so a site built here, a Kiption reader and a hosted Kip app read as one family.

The theme is one stylesheet, `src/Site/assets/kipcms.css`. It has no script, no web fonts and no images. Colors and type are the shared tokens; everything else is plain CSS built from them.

## Shared Tokens

The token blocks at the top of `kipcms.css` are copied unchanged from `public/assets/reader.css` in the Kiption repository. A test keeps the sheet free of imports and font files, and the values below are the ones to keep in step with Kiption.

| Token | Light value | Use |
| --- | --- | --- |
| `--bg` | `#f8f7f3` | Page background |
| `--ink`, `--ink-2`, `--muted` | `#1c2320`, `#4b544e`, `#5f6962` | Text, from strongest to quietest |
| `--line`, `--line-strong`, `--hover` | `#e4e2da`, `#d6d3c9`, `#efede6` | Hairlines and hover fill |
| `--accent`, `--accent-hover` | `#1f4f42`, `#2a6a58` | Links, current item, focus |
| `--visited` | `#64506e` | Visited links in the article body |
| `--surface`, `--pill-bg` | `#fff`, `#e3ece6` | Cards, code blocks, tag chips |
| `--danger`, `--danger-bg`, `--danger-line` | `#b3261e`, `#f6e3de`, `#e8c2b8` | Error notices |
| `--serif`, `--sans`, `--mono` | system stacks | Headings and body, interface, code |
| `--read-size`, `--read-lh`, `--read-width` | `19px`, `1.7`, `640px` | The reading column |

Fonts are system stacks only, so nothing is fetched from another host. The primary action uses the fixed brand green `#1f4f42` in both light and dark, as Kiption does.

Other shared habits: square corners, no shadows, one-pixel hairlines, a 44 pixel tap target on links and buttons, a 1200 pixel shell, and breakpoints at 768 and 1024 pixels. Headings and nav labels use Chicago headline case.

## Dark Mode

Dark mode follows the visitor's system setting through `prefers-color-scheme`. The palette is Kiption's night palette.

Kiption also has a theme switch, which needs JavaScript and a cookie. KipCMS does not ship one, because the public site runs without script. The `html[data-theme]` blocks (`paper`, `sepia`, `night`) are kept in the stylesheet, so a host that sets the attribute itself gets the matching palette.

## Using the Stylesheet

The layout links `/assets/kipcms.css?v=<hash>`. The hash changes when the file changes, so browsers refetch it after an upgrade. The file is served with `Cache-Control: public, max-age=86400` and an ETag, and a static export writes the same bytes to `assets/kipcms.css`.

A host with its own layout receives the link as the `stylesheet` key of the layout hook and can add it to its head, or ignore it. The route can be moved or switched off with the `routes.stylesheet` mount option. After changing the stylesheet on a site with the page cache on, run `cms:deploy` so cached copies are cleared.

Rules are scoped to the classes below, so linking the sheet next to a host's own styles does not restyle the host's markup.

## Class Names

These class names are stable. A host can style them, or reuse the markup.

Shell: `.site`, `.skip-link`, `.site-head`, `.brand`, `.site-nav`, `.site-main`, `.site-foot`, `.foot-brand`, `.foot-nav`.

Content: `.column`, `.page-head`, `.summary`, `.meta`, `.post-item`, `.entry-body`, `.tags`, `.tags-label`, `.chip`, `.related`, `.empty-state`.

Pages and forms: `.pager`, `.search-form`, `.results`, `.join`, `.join-form`, `.notice`, `.notice-error`.

Tables in a page body: `.table-wrap` (the scrolling box around each table), and `.align-left`, `.align-center`, `.align-right` on header and body cells. Alignment is always a class, never an inline style.

Docs: `.docs-layout`, `.docs-nav`, `.docs-content`, `.toc`, `.toc-sub`.

## Hooks

The views emit no class that the stylesheet leaves unstyled, so this list is empty. Pages that carry their own inline style, such as the admin sign-in, are not part of the public theme and are not scanned. A class added to a public view must be styled in the sheet or listed here.

