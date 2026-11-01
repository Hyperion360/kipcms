<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

/**
 * A directory on disk, ready to rsync to a docroot. A file whose size and hash already match is
 * left alone (mtime included), so a repeat build touches nothing and rsync has nothing to send.
 * Files from pages that no longer exist are not deleted here; rsync --delete does that.
 */
final class LocalDestination implements Destination
{
    public function __construct(private readonly string $root)
    {
    }

    public function put(File $file): bool
    {
        $bytes = $file->bytes();
        $path = $this->root . '/' . $file->target;
        if (is_file($path) && filesize($path) === strlen($bytes) && md5_file($path) === md5($bytes)) {
            return false;
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new BuildException("KIP_E_BUILD_WRITE: cannot create $dir.");
        }
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $bytes) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new BuildException("KIP_E_BUILD_WRITE: cannot write $path.");
        }
        return true;
    }
}
