<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Backup;

/**
 * The work behind `bin/kip cms:backup`: one consistent copy of cms.sqlite (the tables files cannot
 * rebuild) made with the framework's online-safe `VACUUM INTO`, zipped, with old archives pruned.
 * The page cache database is disposable and is left out.
 */
final class Backups
{
    public const DEFAULT_KEEP_DAYS = 14;

    /**
     * @param array<string, mixed> $config
     * @return string path of the archive (or of the folder, on a host without ext-zip)
     */
    public static function run(array $config, ?string $dir = null, int $keepDays = self::DEFAULT_KEEP_DAYS, ?\DateTimeImmutable $now = null): string
    {
        $dsn = (string) ($config['db']['dsn'] ?? '');
        $dir = $dir !== null && $dir !== '' ? $dir : rtrim((string) $config['data_dir'], '/') . '/backups';
        $stamp = ($now ?? new \DateTimeImmutable('now'))->format('Ymd-His');
        return (new Backup(['cms' => $dsn], $dir, $keepDays))->run($stamp);
    }
}
