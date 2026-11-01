---
title: Writing Content
slug: write
type: docs
status: published
published_at: 2026-10-27T09:00:00Z
author: danilo
summary: Create a post, page, or docs page as a plain Markdown file.
docs:
  section: guide
  order: 2
---
Run `php bin/kip cms:new post my-first-post` to scaffold a draft. Fill in the header, set `status: published`, and run `php bin/kip cms:reindex`.

## Frontmatter

The header between the `---` lines holds the title, slug, status, date, author, summary, and tags.

## Body

The body is Markdown. Raw HTML is shown as text, never run.
