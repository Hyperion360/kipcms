<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Site-wide settings from content/settings.json. Read from disk on every
 * call, never memoized, so a persistent worker sees an edit immediately and
 * the Tick can hash the same file to know when to purge the page cache.
 */
final class Settings
{
    /** The keys a host app can set under config['cms'] ahead of settings.json. */
    public const HOST_KEYS = ['base_url', 'name', 'language', 'timezone'];

    /**
     * @param array<string, string> $overrides host app values that win over settings.json, keyed by HOST_KEYS
     * @param string $runtimeDir where the save lock lives (see Locks); empty uses the temp fallback
     */
    public function __construct(private readonly string $contentDir, private readonly array $overrides = [], private readonly string $runtimeDir = '')
    {
    }

    /**
     * Settings for an app config: base_url, name, language and timezone from config['cms'] win,
     * settings.json fills in whatever the host leaves out. Every entry point (web, CLI, tick,
     * backups) builds Settings here, so they all read the same precedence.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        $cms = is_array($config['cms'] ?? null) ? $config['cms'] : [];
        $overrides = [];
        foreach (self::HOST_KEYS as $key) {
            $v = $cms[$key] ?? null;
            if (is_string($v) && $v !== '') {
                $overrides[$key] = $v;
            }
        }
        $dir = is_string($config['content_dir'] ?? null) ? $config['content_dir'] : '';
        return new self($dir, $overrides, Locks::runtimeDir($config));
    }

    public function path(): string
    {
        return $this->contentDir . '/settings.json';
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        $raw = @file_get_contents($this->path());
        $data = $raw === false ? null : json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    public function name(): string
    {
        return $this->text('name', 'KipCMS Site');
    }

    public function description(): string
    {
        return $this->text('description', '');
    }

    public function baseUrl(): string
    {
        return rtrim($this->text('base_url', ''), '/');
    }

    /** "Organization" (default) or "Person" for a solo site; the JSON-LD publisher type. */
    public function orgType(): string
    {
        return strtolower($this->text('org_type', 'Organization')) === 'person' ? 'Person' : 'Organization';
    }

    /** Publisher name for JSON-LD; defaults to the site name. */
    public function orgName(): string
    {
        return $this->text('org_name', $this->name());
    }

    /** Absolute http(s) logo URL for the JSON-LD publisher, or ''. */
    public function logo(): string
    {
        $v = $this->all()['logo'] ?? null;
        return is_string($v) && self::webUrl($v) ? $v : '';
    }

    /**
     * Profile links for the JSON-LD publisher's sameAs: strings that are absolute http(s) URLs
     * without whitespace or markup characters; anything else in the file is ignored.
     *
     * @return list<string>
     */
    public function sameAs(): array
    {
        $raw = $this->all()['same_as'] ?? null;
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $v) {
            if (is_string($v) && self::webUrl($v)) {
                $out[] = $v;
            }
        }
        return array_values(array_unique($out));
    }

    private static function webUrl(string $v): bool
    {
        return preg_match('#^https?://[^\\s<>"\'\\x00-\\x1f\\\\\\\\]+$#D', $v) === 1;
    }

    /** The analytics beacon switch. Off unless the file says exactly true. */
    public function analytics(): bool
    {
        return ($this->all()['analytics'] ?? false) === true;
    }

    public function timezone(): string
    {
        return $this->text('timezone', 'UTC');
    }

    /** @return list<string> the HOST_KEYS the host app config is overriding, so the admin can say so */
    public function overridden(): array
    {
        return array_keys($this->overrides);
    }

    /** The page language for the html lang attribute: a BCP 47 tag, "en" by default. */
    public function language(): string
    {
        $v = $this->text('language', 'en');
        return preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/D', $v) === 1 ? $v : 'en';
    }

    /**
     * Replaces settings.json atomically (temp file, then rename), so a reader never sees half a
     * file. Callers pass the whole map, unknown keys included. For a change that depends on the
     * current contents, use update() so the read and the write share one lock.
     *
     * @param array<string, mixed> $data
     */
    public function write(array $data): void
    {
        $this->locked(fn() => $this->put($data));
    }

    /**
     * Read-modify-write under the shared save lock, so two admins saving at once never lose an
     * edit. $change gets the stored map and returns the new map, or null to leave the file alone.
     * Returns whether the file was written.
     *
     * Do not call the Saver, another Settings write, or anything else that takes the save lock from inside
     * $change: the lock is held while it runs and is not reentrant, so a nested call waits on itself forever.
     *
     * @param \Closure(array<string, mixed>): (array<string, mixed>|null) $change
     */
    public function update(\Closure $change): bool
    {
        return $this->locked(function () use ($change): bool {
            $next = $change($this->all());
            if ($next === null) {
                return false;
            }
            $this->put($next);
            return true;
        });
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function locked(\Closure $work): mixed
    {
        if (!is_dir($this->contentDir) && !@mkdir($this->contentDir, 0775, true) && !is_dir($this->contentDir)) {
            throw new \RuntimeException('cannot create ' . $this->contentDir);
        }
        // The same lock the Saver takes, so a settings write never lands in the middle of a content save.
        $lock = @fopen(Locks::file('kip-save.lock', $this->contentDir, $this->runtimeDir), 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('cannot lock the content directory for a settings write');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string, mixed> $data */
    private function put(array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        $tmp = $this->contentDir . '/.settings.json.tmp.' . bin2hex(random_bytes(6));
        try {
            if (file_put_contents($tmp, $json) !== strlen($json)) {
                throw new \RuntimeException("short write to $tmp");
            }
            if (is_file($this->path())) {
                @chmod($tmp, fileperms($this->path()) & 0777);
            }
            if (!rename($tmp, $this->path())) {
                throw new \RuntimeException('cannot replace ' . $this->path());
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** Hash of the file bytes plus the host overrides, '' when neither exists; a change to either purges the page cache. */
    public function hash(): string
    {
        $raw = @file_get_contents($this->path());
        if ($raw === false && $this->overrides === []) {
            return '';
        }
        $extra = $this->overrides === [] ? '' : json_encode($this->overrides, JSON_THROW_ON_ERROR);
        return hash('sha256', ($raw === false ? '' : $raw) . $extra);
    }

    private function text(string $key, string $default): string
    {
        if (isset($this->overrides[$key])) {
            return $this->overrides[$key];
        }
        $v = $this->all()[$key] ?? null;
        return is_string($v) && $v !== '' ? $v : $default;
    }
}
