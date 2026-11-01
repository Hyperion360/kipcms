# Backup

Plan for two kinds of data: files you wrote, and a small set of records only the database holds.

## What to Back Up

| What | Where | How |
|---|---|---|
| Your content | `content/` | Keep it in git. Every page, author, and the settings file are plain text. |
| Uploaded media | `public/media/` | Copy the folder. It is not in `content/`. |
| Records the database owns | `data/cms.sqlite` | A consistent copy of the file, below. |

The `data/cms.sqlite` file holds two kinds of tables. The index tables (content, authors, tags, search, rendered HTML) are rebuilt from your files by `php bin/kip cms:reindex`, so they need no backup. The other tables cannot be rebuilt from files:

- `revisions`: saved history of each file.
- `media_index`: the media library records and alt text.
- `members`: signups.
- `redirects`: stored redirects.
- `events`: analytics events.
- `gsc_pages` and `gsc_queries`: imported Search Console numbers.
- `users`: admin accounts.

Reindexing leaves these untouched.

`data/cache.sqlite` is the page cache. It is disposable. Do not back it up.

## Take a Consistent Copy

The database runs in write-ahead mode, so copying the file with `cp` while the site is busy can miss recent writes. Use SQLite's own tools instead:

    sqlite3 data/cms.sqlite ".backup /backups/cms-$(date +%F).sqlite"

or

    sqlite3 data/cms.sqlite "VACUUM INTO '/backups/cms-$(date +%F).sqlite'"

Both produce a single clean file and are safe while the site is serving requests. `VACUUM INTO` needs a destination file that does not exist yet.

A nightly cron line is enough:

    15 3 * * * cd /path/to/site && sqlite3 data/cms.sqlite ".backup /backups/cms-$(date +\%F).sqlite"

## Restore

1. Put `content/` and `public/media/` back from git and your media copy.
2. Copy the saved database to `data/cms.sqlite`.
3. Run `php bin/kip cms:reindex` to rebuild the index tables from the files.

If you only have `content/`, you still get the whole public site back from step 3. What you lose is history, members, stored redirects, analytics, and admin accounts. Create an admin again with `php bin/kip user:create`.

## About the Framework Backup Class

The Kip framework includes a backup class that makes a dated zip of SQLite files with `VACUUM INTO` and can copy it to S3. KipCMS does not wire it to a command, so there is no `bin/kip backup`. Use the commands above, or call that class from your own script.
