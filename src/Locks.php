<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Where lock files live. A lock is runtime state, so it goes in the runtime directory
 * (config `runtime_dir`, default the data directory), never in the content tree: content/ is
 * what a repo tracks and what a deploy replaces, and a lock file there shows up as a stray change.
 *
 * A caller built without a config falls back to a per-content-tree folder under the system
 * temp directory, so two processes on the same tree still agree on the lock.
 */
final class Locks
{
    /** @param array<string, mixed> $config */
    public static function runtimeDir(array $config): string
    {
        foreach (['runtime_dir', 'data_dir'] as $key) {
            $v = $config[$key] ?? null;
            if (is_string($v) && $v !== '') {
                return rtrim($v, '/');
            }
        }
        return '';
    }

    /** The absolute path of the lock file called $name, creating its folder; $runtimeDir '' uses the temp fallback for $key. */
    public static function file(string $name, string $key, string $runtimeDir = ''): string
    {
        $dir = $runtimeDir !== '' ? rtrim($runtimeDir, '/') : sys_get_temp_dir() . '/kipcms-locks-' . substr(sha1($key), 0, 12);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("cannot create the lock directory: $dir");
        }
        return $dir . '/' . $name;
    }
}
