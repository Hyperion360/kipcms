---
title: Publishing
slug: publish
type: docs
status: published
published_at: 2026-10-27T09:00:00Z
author: danilo
summary: What the publish gate checks and how scheduled posts go live.
docs:
  section: guide
  order: 3
---
A file passes the publish gate when it has a valid title, slug, date, author, and summary. Reindexing lists every problem it finds.

## Scheduling

Set `status: scheduled` and a future `published_at`. The tick flips it to published when the time arrives.
