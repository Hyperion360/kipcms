<?php
declare(strict_types=1);

namespace Kip\Cms\Site;

use Kip\Cms\Maintenance;
use Kip\Cms\Tick;

/**
 * The command line for a site that uses KipCMS: `php bin/kip cms:reindex`, `cms:build`, and the rest.
 * An app's own bin script is two lines: load the config and the boot closure, then
 * `exit(Console::run($argv, $config, $boot, __FILE__));`. Nothing here calls exit(), so the
 * commands can be driven from a test.
 */
final class Console
{
    public const USAGE = "Usage: php bin/kip cms:new | cms:reindex | cms:deploy | cms:tick | cms:validate | cms:sitemap | cms:redirect | cms:backup | cms:gsc:fetch | cms:build | schedule:run | user:create\n";

    /**
     * @param list<string> $argv the full argument vector: script name, command, then its arguments
     * @param array<string, mixed> $config the app config the commands read (db, content_dir, cache_db, ...)
     * @param \Closure(array<string, mixed>): \Kip\App $boot builds the app for commands that render pages (cms:build)
     * @param string $script the path of the calling bin script, which schedule:run hands to the scheduler
     * @param resource|null $out where normal output goes (default STDOUT); a test passes a php://memory stream
     * @param resource|null $err where notes and errors go (default STDERR)
     * @param resource|null $in where cms:redirect --stdin and user:create read from (default STDIN)
     * @param string|null $configFile the config file the caller loaded, passed on to build workers so they read the same one
     */
    public static function run(array $argv, array $config, \Closure $boot, string $script, $out = null, $err = null, $in = null, ?string $configFile = null): int
    {
        return (new self($out ?? STDOUT, $err ?? STDERR, $in ?? STDIN, $configFile))->dispatch($argv, $config, $boot, $script);
    }

    /**
     * @param resource $out
     * @param resource $err
     * @param resource $in
     */
    private function __construct(private $out, private $err, private $in, private readonly ?string $configFile = null)
    {
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function dispatch(array $argv, array $config, \Closure $boot, string $script): int
    {
        if (isset($config['data_dir']) && !is_dir((string) $config['data_dir'])) {
            mkdir((string) $config['data_dir'], 0775, true);
        }
        return match ($argv[1] ?? '') {
            'cms:reindex' => $this->cmdCmsReindex($argv, $config, $boot, $script),
            'cms:deploy' => $this->cmdCmsDeploy($argv, $config, $boot, $script),
            'cms:tick' => $this->cmdCmsTick($argv, $config, $boot, $script),
            'cms:validate' => $this->cmdCmsValidate($argv, $config, $boot, $script),
            'cms:backup' => $this->cmdCmsBackup($argv, $config, $boot, $script),
            'cms:sitemap' => $this->cmdCmsSitemap($argv, $config, $boot, $script),
            'user:create' => $this->cmdUserCreate($argv, $config, $boot, $script),
            'cms:redirect' => $this->cmdCmsRedirect($argv, $config, $boot, $script),
            'cms:gsc:fetch' => $this->cmdCmsGscFetch($argv, $config, $boot, $script),
            'cms:build' => $this->cmdCmsBuild($argv, $config, $boot, $script),
            'cms:new' => $this->cmdCmsNew($argv, $config, $boot, $script),
            'schedule:run' => $this->cmdScheduleRun($argv, $config, $boot, $script),
            default => $this->usage(),
        };
    }

    private function usage(): int
    {
        fwrite($this->err, self::USAGE);
        return 2;
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdCmsReindex(array $argv, array $config, \Closure $boot, string $script): int
    {
        $r = Maintenance::fromConfig($config)->reindex();
        fwrite($this->out, sprintf("Indexed %d files, %d errors, page cache purged.\n", count($r->indexed), count($r->errors)));
        foreach ($r->errors as $path => $why) {
            fwrite($this->err, "$path: $why\n");
        }
        // Validator hints: warnings only, they never change the exit code.
        $v = Maintenance::fromConfig($config)->validate();
        if (!$v->isEmpty()) {
            fwrite($this->err, sprintf("%d validation %s:\n", $v->total(), $v->total() === 1 ? 'problem' : 'problems'));
            foreach ($v->shown() as $violation) {
                fwrite($this->err, '  ' . $violation . "\n");
            }
            if ($v->hidden() > 0) {
                fwrite($this->err, sprintf("  ... and %d more\n", $v->hidden()));
            }
        }
        return $r->errors === [] ? 0 : 1;
    }

    /**
     * The one command a deploy script runs: rebuild the index, then clear the whole page cache,
     * because a template, config or route change alters pages no content write touched. With
     * --validate, content problems also fail the run, so a deploy stops before a bad tree goes live.
     * Exit 0 clean, 1 when a file could not be indexed or (with --validate) validation found problems.
     *
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdCmsDeploy(array $argv, array $config, \Closure $boot, string $script): int
    {
        $flags = array_slice($argv, 2);
        $validate = in_array('--validate', $flags, true);
        $unknown = array_values(array_diff($flags, ['--validate']));
        if ($unknown !== []) {
            fwrite($this->err, "Usage: php bin/kip cms:deploy [--validate]\n");
            return 2;
        }
        $m = Maintenance::fromConfig($config);
        $r = $m->deploy();
        fwrite($this->out, sprintf("Indexed %d files, %d errors, whole page cache cleared.\n", count($r->indexed), count($r->errors)));
        foreach ($r->errors as $path => $why) {
            fwrite($this->err, "$path: $why\n");
        }
        $failed = $r->errors !== [];
        if ($validate) {
            $v = $m->validate();
            if ($v->isEmpty()) {
                fwrite($this->out, "No validation problems.\n");
            } else {
                $failed = true;
                fwrite($this->err, sprintf("%d validation %s:\n", $v->total(), $v->total() === 1 ? 'problem' : 'problems'));
                foreach ($v->shown() as $violation) {
                    fwrite($this->err, '  ' . $violation . "\n");
                }
                if ($v->hidden() > 0) {
                    fwrite($this->err, sprintf("  ... and %d more\n", $v->hidden()));
                }
            }
        }
        return $failed ? 1 : 0;
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdCmsTick(array $argv, array $config, \Closure $boot, string $script): int
    {
        $r = Tick::fromConfig($config)->run();
        if (!$r->ran) {
            fwrite($this->out, "Skipped: another tick is running.\n");
            return 0;
        }
        fwrite($this->out, sprintf(
            "Flipped %d scheduled, scanned %d changed files, cache %s, pruned %d old analytics events.\n",
            count($r->flipped),
            count($r->drift),
            $r->purged ? 'purged' : 'untouched',
            $r->eventsPruned
        ));
        foreach ($r->errors as $path => $why) {
            fwrite($this->err, "$path: $why\n");
        }
        // Like cms:reindex: a file that could not be read is a failure the cron should show.
        return $r->errors === [] ? 0 : 1;
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdCmsValidate(array $argv, array $config, \Closure $boot, string $script): int
    {
        // Rebuilds the index first (it is disposable), so author references resolve against fresh data.
        $m = Maintenance::fromConfig($config);
        $r = $m->reindex();
        foreach ($r->errors as $path => $why) {
            fwrite($this->err, "$path: $why\n");
        }
        $v = $m->validate();
        if ($v->isEmpty()) {
            fwrite($this->out, "No validation problems.\n");
        } else {
            fwrite($this->out, sprintf("%d validation %s:\n", $v->total(), $v->total() === 1 ? 'problem' : 'problems'));
            foreach ($v->shown() as $violation) {
                fwrite($this->out, '  ' . $violation . "\n");
            }
            if ($v->hidden() > 0) {
                fwrite($this->out, sprintf("  ... and %d more\n", $v->hidden()));
            }
        }
        foreach ($m->notes() as $note) {
            fwrite($this->out, "Note: $note\n");
        }
        return $v->isEmpty() && $r->errors === [] ? 0 : 1;
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdCmsBackup(array $argv, array $config, \Closure $boot, string $script): int
    {
        // php bin/kip cms:backup [--dir=path] [--keep-days=14]
        $flags = [];
        foreach (array_slice($argv, 2) as $a) {
            [$k, $v] = array_pad(explode('=', ltrim($a, '-'), 2), 2, '');
            $flags[$k] = $v;
        }
        $keep = $flags['keep-days'] ?? (string) \Kip\Cms\Backups::DEFAULT_KEEP_DAYS;
        if (array_diff_key($flags, ['dir' => 1, 'keep-days' => 1]) !== [] || preg_match('/^[1-9][0-9]{0,4}$/D', $keep) !== 1) {
            fwrite($this->err, "Usage: php bin/kip cms:backup [--dir=path] [--keep-days=14]\n");
            return 2;
        }
        try {
            $out = \Kip\Cms\Backups::run($config, ($flags['dir'] ?? '') !== '' ? $flags['dir'] : null, (int) $keep);
        } catch (\Throwable $e) {
            fwrite($this->err, 'Backup failed: ' . $e->getMessage() . "\n");
            return 1;
        }
        fwrite($this->out, "Backup written to $out\n");
        return 0;
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdCmsSitemap(array $argv, array $config, \Closure $boot, string $script): int
    {
        // Counts what sitemap.xml lists right now, then clears the cached pages so the next request rebuilds it.
        $db = new \Kip\Database((string) $config['db']['dsn']);
        $settings = \Kip\Cms\Settings::fromConfig($config);
        $xml = \Kip\Cms\Sitemap::xml((new \Kip\Cms\Query($db))->sitemapRows(), $settings->baseUrl() ?: 'http://localhost', $settings->timezone(), \Kip\Cms\Site\Urls::fromConfig($config));
        \Kip\Cms\CachePurger::fromConfig($config)->purgeContent();
        fwrite($this->out, sprintf("Sitemap lists %d URLs, cached pages cleared.\n", substr_count($xml, '<loc>')));
        if ($settings->baseUrl() === '') {
            fwrite($this->err, "Note: base_url is not set in settings.json, so the live site answers 404 for /sitemap.xml.\n");
        }
        return 0;
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdUserCreate(array $argv, array $config, \Closure $boot, string $script): int
    {
        // php bin/kip user:create <email> [password] [--admin]
        // Without the password argument it is read from the first line of stdin, which keeps it out of
        // the shell history and the process list.
        $args = array_values(array_filter(array_slice($argv, 2), static fn(string $a): bool => !str_starts_with($a, '--')));
        $email = $args[0] ?? '';
        $password = $args[1] ?? null;
        if ($password === null && $email !== '') {
            $line = fgets($this->in);
            $password = $line === false ? '' : rtrim($line, "\r\n");
        }
        if ($email === '' || strlen((string) $password) < 8) {
            fwrite($this->err, "Usage: php bin/kip user:create <email> [password] [--admin]\nThe password needs at least 8 characters. Leave it off the command line to pipe it in: printf '%s\\n' \"\$PASSWORD\" | php bin/kip user:create <email> --admin\n");
            return 2;
        }
        $pdo = \Kip\Cms\ContentDb::open(substr((string) $config['db']['dsn'], strlen('sqlite:')));
        \Kip\Cms\ContentDb::migrate($pdo);
        try {
            $pdo->prepare('INSERT INTO users (email, password_hash, is_admin) VALUES (?, ?, ?)')
                ->execute([$email, password_hash((string) $password, PASSWORD_DEFAULT), in_array('--admin', $argv, true) ? 1 : 0]);
        } catch (\PDOException) {
            fwrite($this->err, "A user with that email already exists.\n");
            return 1;
        }
        fwrite($this->out, "Created $email.\n");
        return 0;
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdCmsRedirect(array $argv, array $config, \Closure $boot, string $script): int
    {
        // php bin/kip cms:redirect <from> <to> [--status=301|302] [--reason=text]
        // php bin/kip cms:redirect --stdin [--status=...] [--reason=...]   (lines of "from<TAB>to")
        $flags = [];
        $args = [];
        foreach (array_slice($argv, 2) as $a) {
            if (str_starts_with($a, '--')) {
                [$k, $v] = array_pad(explode('=', substr($a, 2), 2), 2, '');
                $flags[$k] = $v;
            } else {
                $args[] = $a;
            }
        }
        $usage = "Usage: php bin/kip cms:redirect <from> <to> [--status=301|302] [--reason=text]\n"
            . "       php bin/kip cms:redirect --stdin [--status=301|302] [--reason=text]   (one \"from<TAB>to\" per line)\n";
        $status = (int) ($flags['status'] ?? 301);
        $stdin = array_key_exists('stdin', $flags);
        if (($stdin && $args !== []) || (!$stdin && count($args) !== 2) || array_diff_key($flags, ['status' => 1, 'reason' => 1, 'stdin' => 1]) !== []) {
            fwrite($this->err, $usage);
            return 2;
        }
        $pdo = \Kip\Cms\ContentDb::open(substr((string) $config['db']['dsn'], strlen('sqlite:')));
        \Kip\Cms\ContentDb::migrate($pdo);
        $redirects = new \Kip\Cms\Redirects($pdo, \Kip\Cms\CachePurger::fromConfig($config));
        $reason = ($flags['reason'] ?? '') !== '' ? $flags['reason'] : 'cli';
        if ($stdin) {
            $r = $redirects->bulk((string) stream_get_contents($this->in), $status, $reason);
            fwrite($this->out, sprintf("Added or changed %d, unchanged %d, refused %d.\n", count($r['applied']), $r['unchanged'], count($r['errors'])));
            foreach ($r['errors'] as $e) {
                fwrite($this->err, $e . "\n");
            }
            foreach ($r['shadowed'] as $p) {
                fwrite($this->err, "Note: $p is a live page, so its redirect has no effect until that page is removed or renamed.\n");
            }
            return $r['errors'] === [] ? 0 : 1;
        }
        try {
            $changed = $redirects->put($args[0], $args[1], $status, $reason);
        } catch (\Kip\Cms\RedirectException $e) {
            fwrite($this->err, $e->getMessage() . "\n");
            return 1;
        }
        fwrite($this->out, ($changed ? 'Redirect saved: ' : 'Already in place: ') . "{$args[0]} -> {$args[1]} ($status), page cache purged.\n");
        if ($redirects->shadowedByLivePage($args[0])) {
            fwrite($this->err, "Note: {$args[0]} is a live page, so this redirect has no effect until that page is removed or renamed.\n");
        }
        return 0;
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdCmsGscFetch(array $argv, array $config, \Closure $boot, string $script): int
    {
        // php bin/kip cms:gsc:fetch [--date=YYYY-MM-DD]
        $date = null;
        foreach (array_slice($argv, 2) as $a) {
            if (str_starts_with($a, '--date=')) {
                $date = substr($a, 7);
            } else {
                fwrite($this->err, "Usage: php bin/kip cms:gsc:fetch [--date=YYYY-MM-DD]\n");
                return 2;
            }
        }
        $pdo = \Kip\Cms\ContentDb::open(substr((string) $config['db']['dsn'], strlen('sqlite:')));
        \Kip\Cms\ContentDb::migrate($pdo);
        $gsc = \Kip\Cms\Gsc::fromConfig($pdo, $config);
        try {
            $done = $gsc->fetch($date);
        } catch (\Kip\Cms\GscException $e) {
            fwrite($this->err, 'Search Console import failed: ' . $e->getMessage() . "\n");
            return 1;
        }
        foreach ($done as $d => $n) {
            fwrite($this->out, sprintf("%s: %d pages, %d queries stored.\n", $d, $n['pages'], $n['queries']));
        }
        return 0;
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdCmsBuild(array $argv, array $config, \Closure $boot, string $script): int
    {
        // php bin/kip cms:build [--out=DIR] [--origin=URL] [--assets=DIR]
        // php bin/kip cms:build --s3-bucket=NAME --s3-endpoint=URL [--s3-region=R] [--s3-prefix=P] [--s3-virtual-host] [--origin=URL]
        // Add --prune to delete files the build no longer produces, --dry-run to list them without writing or deleting.
        // A prune needs an empty or previously built directory (or, on S3, a --s3-prefix); --prune-keep=PATH (repeatable) protects extra paths.
        // S3 credentials come from the environment only: KIP_S3_ACCESS_KEY_ID and KIP_S3_SECRET_ACCESS_KEY
        // (AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY are read when those are unset).
        $flags = [];
        $pruneKeep = [];
        foreach (array_slice($argv, 2) as $a) {
            if (!str_starts_with($a, '--')) {
                $flags['?'] = $a;
                continue;
            }
            [$k, $v] = array_pad(explode('=', substr($a, 2), 2), 2, '');
            if ($k === 'prune-keep') {
                $pruneKeep[] = $v;
            }
            $flags[$k] = $v;
        }
        $usage = "Usage: php bin/kip cms:build [--out=DIR] [--origin=https://origin.example.com] [--assets=DIR] [--prune [--prune-keep=PATH ...]] [--dry-run] [--alias-pages] [--client-search] [--jobs=N|auto]\n"
            . "       php bin/kip cms:build --s3-bucket=NAME --s3-endpoint=https://... [--s3-region=us-east-1] [--s3-prefix=P] [--s3-virtual-host] [--origin=URL]\n"
            . "S3 credentials: set KIP_S3_ACCESS_KEY_ID and KIP_S3_SECRET_ACCESS_KEY in the environment (never on the command line).\n";
        $known = ['out', 'origin', 'assets', 's3-bucket', 's3-endpoint', 's3-region', 's3-prefix', 's3-virtual-host', 'prune', 'prune-keep', 'dry-run', 'alias-pages', 'client-search', 'jobs', 'worker', 'worker-out'];
        $toS3 = array_key_exists('s3-bucket', $flags) || array_key_exists('s3-endpoint', $flags);
        if (array_diff_key($flags, array_flip($known)) !== []
            || ($toS3 && (($flags['s3-bucket'] ?? '') === '' || ($flags['s3-endpoint'] ?? '') === '' || array_key_exists('out', $flags)))
            || (!$toS3 && array_intersect_key($flags, array_flip(['s3-region', 's3-prefix', 's3-virtual-host'])) !== [])
            || ($pruneKeep !== [] && (!(array_key_exists('prune', $flags) || array_key_exists('dry-run', $flags)) || $toS3 || in_array('', $pruneKeep, true)))
            || (($flags['prune'] ?? '') !== '' || ($flags['dry-run'] ?? '') !== '' || ($flags['alias-pages'] ?? '') !== '' || ($flags['client-search'] ?? '') !== '')
            || (array_key_exists('jobs', $flags) && preg_match('/^([1-9][0-9]{0,2}|auto)$/D', $flags['jobs']) !== 1)
            || (array_key_exists('worker', $flags) !== array_key_exists('worker-out', $flags))
            || (array_key_exists('worker', $flags) && (preg_match('#^\d+/[1-9]\d*$#D', $flags['worker']) !== 1 || $flags['worker-out'] === '' || array_key_exists('jobs', $flags)))
        ) {
            fwrite($this->err, $usage);
            return 2;
        }
        $buildConfig = $config;
        unset($buildConfig['cache_db']); // a build renders from the index, never from a cache that might be stale
        $origin = (string) ($flags['origin'] ?? (getenv('KIP_ORIGIN') ?: ($config['static_origin'] ?? '')));
        $assets = (string) ($flags['assets'] ?? ($config['public_dir'] ?? (isset($config['app_dir']) ? dirname((string) $config['app_dir']) . '/public' : '')));
        try {
            $exporter = \Kip\Cms\Exporter::fromApp($boot($buildConfig), $origin, $assets, array_key_exists('alias-pages', $flags), array_key_exists('client-search', $flags));
            if (array_key_exists('worker', $flags)) {
                // An internal re-run started by --jobs: render this worker's share of the pages and hand it back through a file.
                [$shard, $of] = array_map('intval', explode('/', $flags['worker']));
                if ($shard >= $of) {
                    fwrite($this->err, $usage);
                    return 2;
                }
                $part = $exporter->renderShard($exporter->enumerate(), $shard, $of);
                if (file_put_contents($flags['worker-out'], serialize($part)) === false) {
                    fwrite($this->err, "Build failed: KIP_E_BUILD_WRITE: cannot write {$flags['worker-out']}.\n");
                    return 1;
                }
                return 0;
            }
            $jobs = ($flags['jobs'] ?? '1') === 'auto' ? \Kip\Cms\Export\Workers::cpuCount() : (int) ($flags['jobs'] ?? 1);
            if ($jobs > 1 && !\Kip\Cms\Export\Workers::available()) {
                fwrite($this->err, "Note: --jobs needs proc_open, which this PHP has disabled, so the build runs in one process.\n");
                $jobs = 1;
            }
            if ($jobs > 1) {
                $command = [PHP_BINARY, $script, 'cms:build', '--assets=' . $assets];
                if ($origin !== '') {
                    $command[] = '--origin=' . $origin;
                }
                foreach (['alias-pages', 'client-search'] as $f) {
                    if (array_key_exists($f, $flags)) {
                        $command[] = "--$f";
                    }
                }
                $exporter->useWorkers(new \Kip\Cms\Export\Workers($command, $jobs, $this->configFile === null ? null : ['KIP_CONFIG' => $this->configFile]));
            }
            if ($toS3) {
                $key = (string) (getenv('KIP_S3_ACCESS_KEY_ID') ?: getenv('AWS_ACCESS_KEY_ID'));
                $secret = (string) (getenv('KIP_S3_SECRET_ACCESS_KEY') ?: getenv('AWS_SECRET_ACCESS_KEY'));
                if ($key === '' || $secret === '') {
                    fwrite($this->err, "Set KIP_S3_ACCESS_KEY_ID and KIP_S3_SECRET_ACCESS_KEY in the environment.\n");
                    return 2;
                }
                $destination = new \Kip\Cms\Export\S3Destination(new \Kip\Cms\S3(
                    $flags['s3-endpoint'],
                    $flags['s3-bucket'],
                    ($flags['s3-region'] ?? '') !== '' ? $flags['s3-region'] : 'us-east-1',
                    $key,
                    $secret,
                    new \Kip\Cms\StreamS3Transport(),
                    !array_key_exists('s3-virtual-host', $flags),
                    $flags['s3-prefix'] ?? ''
                ));
                $where = 's3://' . $flags['s3-bucket'];
            } else {
                $out = ($flags['out'] ?? '') !== '' ? $flags['out'] : (isset($config['app_dir']) ? dirname((string) $config['app_dir']) . '/dist' : '');
                if ($out === '') {
                    fwrite($this->err, "Pass --out=DIR, or set app_dir in the config so the build can default to dist/ beside it. A public folder is copied only when public_dir is set in the config or --assets=DIR is passed.\n");
                    return 2;
                }
                $destination = new \Kip\Cms\Export\LocalDestination($out, $pruneKeep);
                $where = $out;
            }
            $report = $exporter->build($destination, array_key_exists('prune', $flags), array_key_exists('dry-run', $flags));
        } catch (\Kip\Cms\Export\BuildException | \Kip\Cms\S3Exception $e) {
            fwrite($this->err, 'Build failed: ' . $e->getMessage() . "\n");
            return 1;
        }
        foreach ($report->warnings as $w) {
            fwrite($this->err, "Note: $w\n");
        }
        $n = count($report->pruned);
        if ($report->dryRun) {
            fwrite($this->out, sprintf("Dry run: nothing written or deleted. Would delete %d %s from %s%s\n", $n, $n === 1 ? 'file' : 'files', $where, $n === 0 ? '.' : ':'));
            foreach ($report->pruned as $t) {
                fwrite($this->out, "  $t\n");
            }
            if ($report->kept !== []) {
                fwrite($this->out, "Kept (protected): " . implode(', ', $report->kept) . "\n");
            }
            return 0;
        }
        fwrite($this->out, sprintf("Built %d files into %s: %d written, %d unchanged.\n", $report->total(), $where, count($report->written), $report->skipped));
        if (array_key_exists('prune', $flags)) {
            fwrite($this->out, sprintf("Deleted %d stale %s.\n", $n, $n === 1 ? 'file' : 'files'));
            if ($report->kept !== []) {
                fwrite($this->out, "Kept (protected): " . implode(', ', $report->kept) . "\n");
            }
        }
        return 0;
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdCmsNew(array $argv, array $config, \Closure $boot, string $script): int
    {
        // php bin/kip cms:new <post|page|docs> <slug> [--section=NAME]
        $usage = "Usage: php bin/kip cms:new <post|page|docs> <slug> [--section=NAME]   (--section is required for docs)\n";
        $flags = [];
        $args = [];
        foreach (array_slice($argv, 2) as $a) {
            if (str_starts_with($a, '--')) {
                [$k, $v] = array_pad(explode('=', substr($a, 2), 2), 2, '');
                $flags[$k] = $v;
            } else {
                $args[] = $a;
            }
        }
        if (count($args) !== 2 || array_diff_key($flags, ['section' => 1]) !== []) {
            fwrite($this->err, $usage);
            return 2;
        }
        try {
            $created = \Kip\Cms\Skeleton::create((string) $config['content_dir'], $args[0], $args[1], $flags['section'] ?? '');
        } catch (\InvalidArgumentException $e) {
            fwrite($this->err, $e->getMessage() . "\n" . $usage);
            return 2;
        } catch (\RuntimeException $e) {
            fwrite($this->err, $e->getMessage() . "\n");
            return 1;
        }
        fwrite($this->out, "Created {$config['content_dir']}/$created as a draft. Edit it, then run: php bin/kip cms:reindex\n");
        return 0;
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): \Kip\App $boot
     */
    private function cmdScheduleRun(array $argv, array $config, \Closure $boot, string $script): int
    {
        // From a once-a-minute system cron entry. Exits non-zero when any due job failed.
        if (!isset($config['app_dir'])) {
            fwrite($this->err, "schedule:run reads app/schedule.php. Set app_dir in the config to the folder that holds schedule.php.\n");
            return 2;
        }
        return (new \Kip\Cron\Scheduler((string) $config['app_dir'], $script))->runDue(new \DateTimeImmutable());
    }
}
