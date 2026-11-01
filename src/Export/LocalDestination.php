<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

/**
 * A directory on disk, ready to rsync to a docroot. A file whose size and hash already match is
 * left alone (mtime included), so a repeat build touches nothing and rsync has nothing to send.
 * Files from pages that no longer exist stay unless prune() runs (the --prune flag), or rsync --delete does it.
 * Prune refuses a non-empty directory with no build marker, and always leaves hosting files and version control alone.
 */
final class LocalDestination implements Destination
{
    /** Written by every real build. A prune only runs in a directory that is empty or holds this file. */
    public const MARKER = '.kip-build';
    /** Top-level names a prune never deletes: version control and the files static hosts read. */
    public const PROTECTED = ['.git', '.well-known', 'CNAME', '.nojekyll', '.htaccess'];

    /** @var list<string> */
    private readonly array $protect;

    /** @param list<string> $keepPaths extra paths under the root (files or directories) a prune must leave alone */
    public function __construct(private readonly string $root, array $keepPaths = [])
    {
        $protect = [self::MARKER, ...self::PROTECTED];
        foreach ($keepPaths as $p) {
            $clean = trim(preg_replace('#^(\./)+#', '', trim($p)) ?? '', '/');
            if ($clean === '' || str_starts_with(trim($p), '/') || preg_match('#(^|/)\.\.(/|$)#', $clean) === 1 || preg_match('#[\x00-\x1f\\\\]#', $clean) === 1) {
                throw new BuildException("KIP_E_BUILD_PRUNE: --prune-keep='$p' must be a path inside the output directory, with no '..'.");
            }
            $protect[] = $clean;
        }
        $this->protect = array_values(array_unique($protect));
    }

    public function assertPrunable(): void
    {
        $root = realpath($this->root);
        if ($root === false || !is_dir($root)) {
            return;
        }
        if (is_file($root . '/' . self::MARKER)) {
            return;
        }
        $entries = scandir($root);
        if ($entries === false || array_diff($entries, ['.', '..']) === []) {
            return;
        }
        throw new BuildException('KIP_E_BUILD_PRUNE: refusing to prune ' . $this->root . ': it is not empty and no build of this site has been written there (it has no ' . self::MARKER . ' file). '
            . 'Run one build without --prune first, or point --out at a directory the build owns.');
    }

    public function markBuilt(): void
    {
        $path = $this->root . '/' . self::MARKER;
        if (!is_dir($this->root) && !@mkdir($this->root, 0775, true) && !is_dir($this->root)) {
            throw new BuildException("KIP_E_BUILD_WRITE: cannot create {$this->root}.");
        }
        if (!is_file($path) && file_put_contents($path, "Written by cms:build. A later --prune may delete other files in this directory.\n") === false) {
            throw new BuildException("KIP_E_BUILD_WRITE: cannot write $path.");
        }
    }

    public function kept(): array
    {
        $root = realpath($this->root);
        if ($root === false) {
            return [];
        }
        $kept = [];
        foreach ($this->protect as $p) {
            if ($p !== self::MARKER && file_exists($root . '/' . $p)) {
                $kept[] = $p;
            }
        }
        sort($kept, SORT_STRING);
        return $kept;
    }

    private function isProtected(string $rel): bool
    {
        foreach ($this->protect as $p) {
            if ($rel === $p || str_starts_with($rel, $p . '/')) {
                return true;
            }
        }
        return false;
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
        $this->assertPrunable();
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
            if ($this->isProtected($rel)) {
                continue;
            }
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
