<?php
declare(strict_types=1);

use Kip\Cms\ContentDb;
use Kip\Cms\Gsc;
use Kip\Cms\Tick;

/**
 * Scheduled jobs, run by `php bin/kip schedule:run` from a once-a-minute system cron entry:
 *
 *   * * * * * cd /path/to/site && php bin/kip schedule:run
 *
 * The tick runs every minute, so one cron line (schedule:run) covers scheduled posts too and you
 * need no separate cms:tick line. It throws when a file could not be read, so the scheduler shows it.
 * The Search Console pull runs nightly. A callable rather than a command string because the
 * scheduler checks command strings against match arms in bin/kip. A failure throws, which the
 * scheduler reports on STDERR; the failure and the last good date are also stored for the admin.
 */
return [
    '* * * * *' => static function (): void {
        $config = require dirname(__DIR__) . '/config.php';
        $errors = Tick::fromConfig($config)->run()->errors;
        if ($errors !== []) {
            throw new RuntimeException('tick skipped: ' . implode('; ', array_map(static fn(string $p, string $w): string => "$p: $w", array_keys($errors), $errors)));
        }
    },
    '30 3 * * *' => static function (): void {
        $config = require dirname(__DIR__) . '/config.php';
        $pdo = ContentDb::open(substr((string) $config['db']['dsn'], strlen('sqlite:')));
        ContentDb::migrate($pdo);
        Gsc::fromConfig($pdo, $config)->fetch();
    },
];
