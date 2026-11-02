<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * One content file: frontmatter plus markdown body. Immutable; with*() return
 * modified copies. hash() is the sha256 of the file bytes as loaded (or of the
 * rendered form once modified), which is what drift detection and optimistic
 * locking compare.
 */
final class Document
{
    /**
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public readonly array $meta,
        public readonly string $body,
        public readonly string $path = '',
        private readonly ?string $raw = null,
        private readonly ?string $yaml = null,
    ) {
    }

    public static function fromString(string $raw, string $path = ''): self
    {
        $text = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        $text = str_replace("\r\n", "\n", $text);
        if (!str_starts_with($text, "---\n") && $text !== '---') {
            return new self([], $text, $path, $raw, '');
        }
        $lines = explode("\n", $text);
        $close = null;
        for ($i = 1, $n = count($lines); $i < $n; $i++) {
            if (rtrim($lines[$i]) === '---') {
                $close = $i;
                break;
            }
        }
        if ($close === null) {
            throw new FrontmatterException('frontmatter block is not closed', $path, 1, 'end the block with a line containing only ---');
        }
        $yaml = implode("\n", array_slice($lines, 1, $close - 1));
        $body = implode("\n", array_slice($lines, $close + 1));
        return new self(Frontmatter::parse($yaml, $path, 2), $body, $path, $raw, $yaml);
    }

    public static function load(string $file, ?string $path = null): self
    {
        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw new \RuntimeException("cannot read content file: $file");
        }
        return self::fromString($raw, $path ?? $file);
    }

    /**
     * @param array<string, mixed> $meta
     */
    public function withMeta(array $meta): self
    {
        return new self($meta, $this->body, $this->path);
    }

    public function withBody(string $body): self
    {
        return new self($this->meta, $body, $this->path);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->meta[$key] ?? $default;
    }

    public function render(): string
    {
        return "---\n" . Frontmatter::serialize($this->meta) . "---\n" . $this->body;
    }

    public function hash(): string
    {
        return hash('sha256', $this->raw ?? $this->render());
    }

    /**
     * Atomic save: write a temp file beside the target, then rename over it,
     * all under an exclusive lock so concurrent writers serialize and a
     * reader never sees a partial file. The lock file lives in $runtimeDir (see Locks), not beside the
     * target. Returns the new file hash.
     */
    public function save(string $file, string $runtimeDir = ''): string
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("cannot create directory: $dir");
        }
        $bytes = $this->render();
        $lock = @fopen(Locks::file('kip-write-' . substr(sha1($dir), 0, 12) . '.lock', $dir, $runtimeDir), 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException("cannot lock directory for write: $dir");
        }
        $tmp = $dir . '/.' . basename($file) . '.tmp.' . bin2hex(random_bytes(6));
        try {
            if (@file_put_contents($tmp, $bytes) !== strlen($bytes)) {
                throw new \RuntimeException("short write to $tmp");
            }
            if (is_file($file)) {
                @chmod($tmp, fileperms($file) & 0777);
            }
            if (!rename($tmp, $file)) {
                throw new \RuntimeException("cannot replace $file");
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return hash('sha256', $bytes);
    }

    public static function slugify(string $text): string
    {
        $s = strtolower($text);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        return trim($s, '-');
    }

    /** The explicit slug, else one derived from the title, else ''. */
    public function slug(): string
    {
        $slug = $this->meta['slug'] ?? null;
        if (is_string($slug) && $slug !== '') {
            return $slug;
        }
        $title = $this->meta['title'] ?? null;
        return is_string($title) ? self::slugify($title) : '';
    }

    /**
     * 1-based file line of a frontmatter key (`docs.order` finds a nested key),
     * recovered by scanning the YAML text. Null when absent.
     */
    public function lineOf(string $field): ?int
    {
        $yaml = $this->yaml ?? Frontmatter::serialize($this->meta);
        if ($yaml === '') {
            return null;
        }
        $parts = explode('.', $field, 2);
        $lines = explode("\n", $yaml);
        $topAt = null;
        foreach ($lines as $i => $l) {
            if (preg_match('/^' . preg_quote($parts[0], '/') . ':/', $l) === 1) {
                $topAt = $i;
                break;
            }
        }
        if ($topAt === null) {
            return null;
        }
        if (!isset($parts[1])) {
            return $topAt + 2;
        }
        for ($i = $topAt + 1, $n = count($lines); $i < $n; $i++) {
            if ($lines[$i] !== '' && $lines[$i][0] !== ' ' && $lines[$i][0] !== '-' && $lines[$i][0] !== '#') {
                break;
            }
            if (preg_match('/^\s+(?:- )?' . preg_quote($parts[1], '/') . ':/', $lines[$i]) === 1) {
                return $i + 2;
            }
        }
        return $topAt + 2;
    }
}
