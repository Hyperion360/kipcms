<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

/**
 * A directory on disk, ready to rsync to a docroot. A file whose size and hash already match is
 * left alone (mtime included), so a repeat build touches nothing and rsync has nothing to send.
 * Files from pages that no longer exist stay unless prune() runs (the --prune flag), or rsync --delete does it.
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

    public function prune(array $keep, bool $dryRun): array
    {
        if ($keep === []) {
            throw new BuildException('KIP_E_BUILD_PRUNE: this build produced no files, so nothing was pruned.');
        }
        if (trim($this->root, '/') === '') {
            throw new BuildException('KIP_E_BUILD_PRUNE: refusing to prune an empty or filesystem root.');
        }
        $root = realpath($this->root);
        if ($root === false || !is_dir($root)) {
            return [];
        }
        $keepSet = array_flip($keep);
        $gone = [];
        // A symlink is a leaf here: the iterator does not descend into it, and unlink() removes the link only.
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        $dirs = [];
        foreach ($it as $info) {
            if (!$info instanceof \SplFileInfo) {
                continue;
            }
            $rel = substr($info->getPathname(), strlen($root) + 1);
            if ($info->isDir() && !$info->isLink()) {
                $dirs[] = $info->getPathname();
                continue;
            }
            if (!isset($keepSet[$rel])) {
                $gone[] = $rel;
            }
        }
        sort($gone, SORT_STRING);
        if ($dryRun) {
            return $gone;
        }
        foreach ($gone as $rel) {
            if (!@unlink($root . '/' . $rel)) {
                throw new BuildException("KIP_E_BUILD_PRUNE: cannot delete $root/$rel.");
            }
        }
        foreach ($dirs as $d) {
            @rmdir($d); // only succeeds when empty
        }
        return $gone;
    }
}
