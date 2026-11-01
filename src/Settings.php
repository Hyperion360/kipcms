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
    public function __construct(private readonly string $contentDir)
    {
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

    public function timezone(): string
    {
        return $this->text('timezone', 'UTC');
    }

    /** Hash of the file bytes, '' when the file is absent. */
    public function hash(): string
    {
        $raw = @file_get_contents($this->path());
        return $raw === false ? '' : hash('sha256', $raw);
    }

    private function text(string $key, string $default): string
    {
        $v = $this->all()[$key] ?? null;
        return is_string($v) && $v !== '' ? $v : $default;
    }
}
