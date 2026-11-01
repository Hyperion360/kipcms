<?php
declare(strict_types=1);

namespace Kip\Cms;

/** What one Indexer pass did. Counts and path lists, nothing hidden. */
final class IndexReport
{
    /** @var list<string> */
    public array $indexed = [];
    /** @var list<string> */
    public array $removed = [];
    public int $unchanged = 0;
    /** @var array<string, string> loser path => winner path */
    public array $collisions = [];
    /** @var array<string, string> old public path => new public path, for every redirect row this pass added or changed */
    public array $redirects = [];
    /** @var array<string, string> path => why it was not indexed (existing row left as is) */
    public array $errors = [];
}
