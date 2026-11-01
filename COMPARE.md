# Why KipCMS

Every claim about KipCMS below maps to a shipped, tested feature. Nothing here is a roadmap item, and where a complaint about another system has no KipCMS answer, it says so.

Claims about other systems come from a competitor review done in October 2026, which read their source code and public discussions. Products change. Check a vendor's current documentation before you decide.

## The Idea

Three good ideas have rarely shared a product. Markdown files as content, which is also the easiest authoring surface for a coding agent. A friendly admin that normal people can log in to. And an index that fixes what flat-file systems get wrong, without making the database the owner of your words. KipCMS adds a page cache with targeted invalidation, search engine basics written for you, and hosting that needs nothing beyond ordinary PHP.

1. **You own the files.** Content is Markdown with a short header. Git holds the history. Delete the database and `php bin/kip cms:reindex` rebuilds the site (`IndexerTest`, `DemoSmokeTest`).
2. **It is fast on purpose.** Each public page is built from one database query, and a test fails if that grows (`QueryBudgetTest`). Cached pages are answered with ETags, and a publish clears only the pages it changes (`CacheInvalidationTest`).
3. **Search engine basics are not a plugin.** Every page has a title, description, canonical link, Open Graph tags, and JSON-LD. The site has a sitemap, a feed, and `robots.txt` (`SeoHeadTest`, `SitemapTest`, `FeedTest`, `RobotsTest`).
4. **Writers and agents use the same files.** The admin edits Markdown. A script writes Markdown. Mistakes come back with a file, a line, a stable code, and a hint (`ValidatorTest`, `FrontmatterTest`, `CliTest`).
5. **Renames do not break links.** Change a slug or move a file and the old address redirects to the new one (`RedirectsTest`).
6. **Two ways to deliver.** Render on demand on shared PHP hosting, or export static files to a folder or an S3-compatible bucket, with output that matches the live render (`BuildTest`).

## If You Are Coming from WordPress, Drupal, or Joomla

The review found the same pattern: SEO tags, schema, and caching come from a stack of plugins or modules, and the stack is where conflicts and slowdowns start. The sources are a Reddit thread on WordPress speed and a speed study that puts the Core Web Vitals pass rate at 38.4 percent. Drupal's steepest complaint is its learning curve. Joomla's is a shrinking extension ecosystem.

KipCMS has no plugin layer to conflict with. SEO, JSON-LD, caching, search, and redirects are in the core and tested. The admin is deliberately small: posts, pages, docs, authors, media, settings, history, and members.

A better fit if you need a large plugin marketplace, a visual page builder, comments, or many languages in one install. KipCMS has none of those.

## If You Are Coming from Ghost

Ghost has a strong native SEO model, and KipCMS borrows several of its good ideas, including honest meta descriptions that never fall back to an auto-generated excerpt. The differences are in hosting and in what happens to your links. Ghost needs Node and MySQL 8. Per its source, renaming a post's slug does not create a redirect, and user redirects are a hand-edited file. Ghost has no page cache of its own and relies on outside invalidation.

KipCMS runs on ordinary PHP with SQLite, redirects renamed slugs automatically, and ships its own page cache. It has no email newsletters and no paid memberships: the members list is an email list and nothing more.

A better fit if you want a polished rich-text editor and newsletters out of the box.

## If You Are Coming from Strapi, Contentful, Payload, or Storyblok

These are headless systems: they store content and leave the website to you. The review found breaking changes between Strapi major versions, admin schema edits that restart the server, dev servers that take 10 to 60 seconds to load in Payload, and per-seat and per-environment pricing creep in Contentful and tiered plans in Storyblok. Where the system is hosted, content lives in its database or service.

KipCMS is the website and the content store in one, and the content is plain files. There is no schema to migrate: a format change is a reindex. There is no HTTP API in v1.

A better fit if several apps and channels must read the same content through an API.

## If You Are Coming from Hugo, Astro, Eleventy, or Jekyll

Static generators have the best files-as-content story and fast output. Their gap is people: writers have no place to log in, previews need a development setup, and a build tool must run somewhere. Hugo's redirect aliases are written by hand. Astro's documentation theme, Starlight, does not emit JSON-LD.

KipCMS keeps the files and adds a writing room over them. Nothing needs to build for the live site, because pages render on demand and are cached. When you want static output anyway, `cms:build` exports it. Docs sites get a sidebar, previous and next links, a table of contents, and search, with no JavaScript.

A better fit if you want the fastest possible build of a large site with a templating language of your own.

## If You Are Coming from Decap, Tina, or Keystatic

Git-backed editors prove that Markdown in a repository works. The review found fragile sign-in flows and a dependency on a Node toolchain. KipCMS has a built-in login and admin, and the same files stay editable in git.

A better fit if your site already lives in a static generator and you only want an editor bolted on.

## If You Are Coming from Grav, Statamic, or Kirby

Flat-file systems share KipCMS's files-first idea. The review found that search and the admin degrade as sites grow, and that relations between content are weak. KipCMS indexes files into SQLite, so listing pages, tags, authors, and full-text search are single indexed queries rather than scans of every file. A manual run on 1,000 posts is in `demo/README.md`.

A better fit if you want a mature add-on ecosystem or a fieldset builder.

## If You Are Coming from Webflow, Wix, or Squarespace

Hosted builders are easy to start and hard to leave: lock-in, thin export, and limited control of SEO. KipCMS content is Markdown you can read in any editor, and you host it yourself.

A better fit if you want drag-and-drop layout and someone else to run the server.

## What KipCMS Deliberately Does Not Build

- No plugin or theme system. Files and the command line are the extension surface.
- No HTTP API, no comments, no multiple languages, no multiple sites in one install.
- No email sending of any kind.
- No paid tiers. The Search Console import uses your own free credentials.

## The Fine Print

- Redirects from addresses that contain a dot or a capital letter cannot fire until the framework router has a hook for them.
- One database query per page is a budget the tests enforce. A feature that needs more is a design change.
- The tick that publishes scheduled posts runs about once a minute.
- The Search Console import has been tested against recorded responses, not a live account.
- The Performance numbers in `demo/README.md` come from one laptop. Measure your own host.

## Sources

- [r/Wordpress, "Why is WordPress slow"](https://www.reddit.com/r/Wordpress/comments/1vg3ma6/why_is_wordpress_slow_breakdown_of_the_typical)
- [PageSpeedMatters, average WordPress site speed](https://www.pagespeedmatters.com/resources/data-studies/average-wordpress-site-speed)
- [r/drupal, "Unpopular opinion"](https://www.reddit.com/r/drupal/comments/1qpjilk/unpopular_opinion)
- [Is Joomla still relevant](https://www.maxsdigit.com/is-joomla-still-relevant-in-2025-and-beyond)
- [r/Ghost, editor complaints](https://www.reddit.com/r/Ghost/comments/n7v2tm/is_there_a_way_to_get_a_custombetter_editor_on)
- [r/Strapi, v5 frustration](https://www.reddit.com/r/Strapi/comments/1qqn7xm/i_love_strapi_v4_get_your_shit_together)
- [r/cms, Contentful pricing](https://www.reddit.com/r/cms/comments/1nf0j80/contentful_pricing_keeps_coming_up_in_client)
- [Payload dev-server discussion](https://github.com/payloadcms/payload/discussions/14230)
- [Storyblok reviews on G2](https://www.g2.com/products/storyblok/reviews?page=2)
- [Hugo forums, file-based CMS](https://discourse.gohugo.io/t/file-based-cms-and-hugo-as-static-site-generator/914/11)
- [Best CMS for Astro](https://xocothemes.com/blog/best-cms-for-astro)
