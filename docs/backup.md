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

## The Backup Command

    php bin/kip cms:backup

makes one zip, `kip-backup-YYYYMMDD-HHMMSS.zip`, holding a consistent copy of `cms.sqlite`. It uses the framework's backup class (`VACUUM INTO`, safe while the site is serving requests) and leaves out the disposable page cache. The folder is `data/backups/` unless you pass `--dir=/path`. The folder is made private (mode 0700) and so is each archive (0600), because the database holds admin accounts and member emails. Archives older than fourteen days are deleted on each run; change that with `--keep-days=30`. On a host without PHP's zip extension the command leaves the plain `.sqlite` copy in the folder instead.

For a nightly run, add one cron line, or an entry in `app/schedule.php`:

    15 3 * * * cd /path/to/site && php bin/kip cms:backup --dir=/backups/site

The command does not copy anything off the machine. A backup on the same disk as the site does not survive losing the disk, so sync the folder somewhere else (rsync, or your host's snapshot tool). To restore, unzip `cms.sqlite` into `data/` and follow the steps above.
