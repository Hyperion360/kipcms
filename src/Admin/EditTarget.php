<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

/** Which content file an editor action is about, and where its screens live. */
final class EditTarget
{
    private function __construct(
        public readonly string $rel,
        public readonly string $stem,
        private readonly string $base,
    ) {
    }

    public static function post(string $stem): self
    {
        return new self("posts/$stem.md", $stem, '/admin/cms/posts');
    }

    /** $dir is `pages`, or a docs section name for a file under docs/<section>/. */
    public static function content(string $dir, string $stem): self
    {
        $rel = $dir === 'pages' ? "pages/$stem.md" : "docs/$dir/$stem.md";
        return new self($rel, $stem, '/admin/cms/content');
    }

    /** The `<dir>/<stem>` suffix content routes use, or the stem alone for posts. */
    private function suffix(): string
    {
        if ($this->base === '/admin/cms/posts') {
            return $this->stem;
        }
        $dir = str_starts_with($this->rel, 'pages/') ? 'pages' : explode('/', $this->rel)[1];
        return "$dir/{$this->stem}";
    }

    public function url(string $action): string
    {
        return "{$this->base}/$action/" . $this->suffix();
    }

    /** Which sidebar entry is current while this file is open. */
    public function listNav(): string
    {
        return $this->base === '/admin/cms/posts' ? 'posts' : 'content';
    }
}
