---
title: Why Files Come First
slug: files-first
status: published
published_at: 2026-10-28T09:00:00Z
author: danilo
summary: Markdown files are the source of truth, and the database is an index you can delete.
tags: [intro, architecture]
---
Every page on this site is a Markdown file with a short header. Git holds the history, an editor or an agent writes the files, and the database only exists to make reads fast.

Delete `data/cms.sqlite`, run `php bin/kip cms:reindex`, and the site comes back exactly as it was.
