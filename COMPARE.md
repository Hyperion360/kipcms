# Why KipCMS

KipCMS is built on one belief: your words should live in files you own, a normal person should be able to log in and edit them, and the database should only be an index you can throw away. Every design choice below follows from that, and every claim about KipCMS maps to a shipped, tested feature.

## What We Chose and Why

1. **Files are the source of truth.** Content is Markdown with a short header, and git holds the history. Systems that keep content in a database turn your writing into something only that system can read, and a restore, a migration, or a vendor change becomes a project. Here, delete the database and `php bin/kip cms:reindex` rebuilds the site (`IndexerTest`, `DemoSmokeTest`).
2. **Pages are one query.** Each public page is built from one database query, and a test fails if that grows (`QueryBudgetTest`). Sites get slow one extra lookup at a time, one per plugin, so we made the budget a failing test instead of a promise. Cached pages are answered with ETags, and a publish clears only the pages it changes (`CacheInvalidationTest`).
3. **Search engine basics ship in the core.** Every page has a title, description, canonical link, Open Graph tags, and JSON-LD. The site has a sitemap, a feed, and `robots.txt` (`SeoHeadTest`, `SitemapTest`, `FeedTest`, `RobotsTest`). When SEO comes from a stack of plugins, the plugins fight each other and nobody owns the result.
4. **Writers and agents use the same files.** The admin edits Markdown. A script writes Markdown. Mistakes come back with a file, a line, a stable code, and a hint (`ValidatorTest`, `FrontmatterTest`, `CliTest`). A second, hidden path for automation drifts away from what the editor does, so there is only one.
5. **Renames never break links.** Change a slug or move a file and the old address redirects to the new one (`RedirectsTest`). Dead links quietly cost a site its search ranking, so the redirect is automatic.
6. **Two ways to deliver.** Render on demand on shared PHP hosting, or export static files to a folder or an S3-compatible bucket, with output that matches the live render (`BuildTest`). The files are the same either way, so hosting stays your choice.

## Against WordPress, Drupal, and Joomla

We think the plugin layer is the problem. SEO tags, schema, and caching arrive from separate plugins or modules written by different people, and the conflicts and slowdowns start where those meet. A speed study puts the Core Web Vitals pass rate for WordPress sites at 38.4 percent. Drupal has a steep learning curve for the people who run it. Joomla's extension ecosystem is shrinking.

KipCMS has no plugin layer, so there is nothing to conflict. SEO, JSON-LD, caching, search, and redirects are in the core and tested. The admin is deliberately small: posts, pages, docs, authors, media, settings, history, and members.

Pick one of those if you need a large plugin marketplace, a visual page builder, comments, or many languages in one install. KipCMS has none of those.

## Against Ghost

Ghost has a strong native SEO model, and we borrowed several of its good ideas, including honest meta descriptions that never fall back to an auto-generated excerpt. We differ on hosting and on links. Ghost needs Node and MySQL 8. Renaming a post's slug does not create a redirect, and user redirects are a hand-edited file. It also has no page cache of its own and relies on outside invalidation. A site that breaks its own inbound links when a writer fixes a typo in a title is a design we would not ship.

KipCMS runs on ordinary PHP with SQLite, redirects renamed slugs on its own, and ships its page cache. It has no email newsletters and no paid memberships: the members list is an email list and nothing more.

Pick Ghost if you want a polished rich-text editor and newsletters out of the box. Our admin is server-rendered with no JavaScript. That keeps it small and fast, and it will not feel like Ghost's editor.

## Against Strapi, Contentful, Payload, and Storyblok

Headless systems store content and leave the website to you, so you build and host two things. We think that is the wrong split for most sites. The split has costs of its own: breaking changes between Strapi major versions, admin schema edits that restart the server, Payload dev servers that take 10 to 60 seconds to load, and per-seat and per-environment pricing in Contentful and Storyblok that grows with the team. On a hosted system, your content sits in someone else's database.

KipCMS is the website and the content store in one, and the content is plain files. A format change is a reindex, not a schema migration. The one thing it lacks is an HTTP API, which v1 does not have.

Pick a headless system if several apps and channels must read the same content through an API.

## Against Hugo, Astro, Eleventy, and Jekyll

Static generators have the best files-as-content story and fast output. We kept both. What they leave out is people: writers have no place to log in, a preview needs a development setup, and a build tool has to run somewhere before anything is live. Hugo's redirect aliases are written by hand. Astro's documentation theme, Starlight, does not emit JSON-LD.

KipCMS keeps the files and adds a writing room over them. Nothing needs to build for the live site, because pages render on demand and are cached. When you want static output anyway, `cms:build` exports it. Docs sites get a sidebar, previous and next links, a table of contents, and search, with no JavaScript.

Pick a static generator if you want the fastest possible build of a very large site, or a templating language of your own.

## Against Decap, Tina, and Keystatic

Git-backed editors prove that Markdown in a repository works, and we agree with them. Their sign-in flows are fragile, and they need a Node toolchain beside your site. KipCMS has a built-in login and admin, and the same files stay editable in git.

Pick one of those if your site already lives in a static generator and you only want an editor bolted on.

## Against Grav, Statamic, and Kirby

Flat-file systems share our files-first idea. Where we part ways is scale: search and the admin slow down as the site grows, because they scan files, and relations between content stay weak. KipCMS indexes the files into SQLite, so listing pages, tags, authors, and full-text search are single indexed queries rather than scans of every file. A manual run on 1,000 posts is in `demo/README.md`.

Pick one of those if you want a mature add-on ecosystem or a fieldset builder.

## Against Webflow, Wix, and Squarespace

Hosted builders are easy to start and hard to leave: lock-in, thin export, and limited control of SEO. We would rather you could walk away at any time. KipCMS content is Markdown you can read in any editor, and you host it yourself.

Pick a hosted builder if you want drag-and-drop layout and someone else to run the server.

## What KipCMS Deliberately Does Not Build

- No plugin or theme system. Files and the command line are the extension surface.
- No HTTP API, no comments, no multiple languages, no multiple sites in one install.
- No email sending of any kind.
- No paid tiers. The Search Console import uses your own free credentials.

## The Fine Print

- One database query per page is a budget the tests enforce. A feature that needs more is a design change.
- The tick that publishes scheduled posts runs about once a minute.
- The Search Console import has been tested against recorded responses, not a live account.
- The performance numbers in `demo/README.md` come from one laptop. Measure your own host.
- Other products change. Check a vendor's current documentation before you decide.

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
