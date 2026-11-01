# Demo site notes

## Search Console import

The nightly import pulls page and query numbers from Google Search Console into the local database and feeds the admin screen at `/admin/cms/performance`. It is optional and costs nothing: a Search Console property and a service account are free.

1. In Google Cloud, create a project, enable the Search Console API, and create a service account. Download its JSON key and keep it outside the repository.
2. In Search Console, open Settings, Users and permissions, and add the service account's email address as a Restricted user.
3. Set two environment variables for the CLI: `KIP_GSC_CREDENTIALS` (path to the JSON key) and `KIP_GSC_SITE` (the property exactly as Search Console lists it, such as `https://example.com/` or `sc-domain:example.com`).
4. Run `php bin/kip cms:gsc:fetch` once. With no date it fetches yesterday, or catches up from the last stored date (at most seven days). `--date=YYYY-MM-DD` fetches one day. Running a date again replaces it, so repeats never double count.
5. For the nightly run, add one system cron line: `* * * * * cd /path/to/site && php bin/kip schedule:run`. The entry in `app/schedule.php` fires at 03:30.

Signing the Google sign-in assertion needs PHP's `openssl` extension, and fetching needs `allow_url_fopen`. If either is missing the command stops and says so. A failed run exits non-zero, and the admin screen shows the error next to the date of the last good snapshot.

## Acting on a kill signal

When a page keeps appearing under Decliners and has no reason to exist, remove or merge it, then send its old address to the best replacement:

    php bin/kip cms:redirect /old-address /new-address --reason=kill-signal

Redirects are permanent (301) by default and the page cache is cleared for you.
