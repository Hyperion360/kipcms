<?php
declare(strict_types=1);

namespace Kip\Cms;

/** What one Tick did. `ran` is false when it was skipped (same minute, or another process holds the lock). */
final class TickReport
{
    public bool $ran = false;
    /** @var list<string> scheduled files flipped to published */
    public array $flipped = [];
    /** @var list<string> files the scan picked up or removed (external edits, drift) */
    public array $drift = [];
    /** @var array<string, string> path => why that file was skipped (broken frontmatter, unreadable); never stops the run */
    public array $errors = [];
    public bool $settingsChanged = false;
    public bool $purged = false;
    /** analytics events older than the retention window that were deleted */
    public int $eventsPruned = 0;
}
