<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

use Kip\Cms\CachePurger;
use Kip\Cms\Document;
use Kip\Cms\Indexer;
use Kip\Cms\Locks;
use Kip\Cms\RedirectException;
use Kip\Cms\Redirects;
use Kip\Cms\Revisions;
use Kip\Cms\Settings;
use Kip\Cms\Site\Urls;
use Kip\Cms\Validator;

/**
 * The only way the admin changes a content file. One write runs these steps in this order,
 * under one lock so two admins never interleave them:
 *
 *   0. mark "purge pending" in cms_meta
 *   1. snapshot the file as it is on disk now into the revisions table
 *   2. replace the file atomically (temp file plus rename)
 *   3. update the index row for that file
 *   4. purge the page cache, then clear the pending mark
 *
 * Files are the truth, so each step is safe to lose to a crash:
 *   - Crash before 2: the file is untouched. The extra revision row is a copy of the live
 *     file; the next save sees the same bytes at the top of the history and adds nothing.
 *   - Crash between 2 and 3: the file is new but the index row is stale. The next drift scan
 *     (Tick, cms:reindex) compares file hashes, finds the mismatch and re-indexes it.
 *   - Crash between 3 and 4: the index is current, so a drift scan sees nothing to do and the
 *     page cache would stay stale. The pending mark from step 0 is still set, and Tick purges
 *     the cache when it finds it, then clears it.
 * Nothing here deletes data before its replacement is safely on disk.
 */
final class Saver
{
    public const PENDING = 'purge_pending';
    /** posts/x.md, pages/x.md, authors/x.md or docs/<section>/x.md: the files the admin may write. */
    private const REL = '~^(?:(?:posts|pages|authors)/' . Validator::SEGMENT . '|docs/' . Validator::SEGMENT . '/' . Validator::SEGMENT . ')\.md$~D';

    private readonly string $root;
    /** @var \Closure(): int */
    private readonly \Closure $clock;
    private readonly Redirects $redirects;
    private readonly Urls $urls;

    /** @param (\Closure(): int)|null $clock unix seconds; injectable for tests */
    public function __construct(
        private readonly \PDO $db,
        private readonly Indexer $indexer,
        private readonly CachePurger $purger,
        private readonly Revisions $revisions,
        private readonly Settings $settings,
        string $contentDir,
        ?\Closure $clock = null,
        ?Urls $urls = null,
        private readonly string $runtimeDir = '',
    ) {
        $this->urls = $urls ?? new Urls();
        $this->root = rtrim($contentDir, '/');
        $this->clock = $clock ?? static fn(): int => time();
        $this->redirects = new Redirects($db, $purger, $this->clock);
    }

    /** Now, in the site's own timezone (settings.json), for timestamps the write path owns. */
    public function now(): \DateTimeImmutable
    {
        try {
            $tz = new \DateTimeZone($this->settings->timezone());
        } catch (\Exception) {
            $tz = new \DateTimeZone('UTC');
        }
        return (new \DateTimeImmutable('@' . ($this->clock)()))->setTimezone($tz);
    }

    public function exists(string $rel): bool
    {
        return preg_match(self::REL, $rel) === 1 && is_file($this->root . '/' . $rel);
    }

    public function load(string $rel): ?Document
    {
        return $this->exists($rel) ? Document::load($this->root . '/' . $rel, $rel) : null;
    }

    /**
     * Runs the ordered steps above. $reason is one of Revisions::REASONS.
     *
     * $expectedHash is the file hash the editor was opened on. It is compared with the bytes on
     * disk inside the save lock, so a check-then-write race is impossible: if they differ the
     * save throws ConflictException and nothing is touched. An edit that already matches disk
     * (a double click) is a no-op, never a conflict. The overwrite path passes the hash the
     * person just reviewed on the conflict screen; the replaced bytes are snapshotted as usual,
     * so both versions stay in history and the earlier writer can be recovered.
     */
    public function write(string $rel, Document $doc, string $by, string $reason, ?string $expectedHash = null): Saved
    {
        if (preg_match(self::REL, $rel) !== 1) {
            throw new \InvalidArgumentException("not an editable content path: $rel");
        }
        $abs = $this->root . '/' . $rel;
        return $this->locked(function () use ($rel, $abs, $doc, $by, $reason, $expectedHash): Saved {
            $prev = is_file($abs) ? (string) file_get_contents($abs) : null;
            if ($prev !== null && $prev === $doc->render()) {
                return new Saved(false, hash('sha256', $prev));
            }
            if ($expectedHash !== null && $prev !== null && !hash_equals(hash('sha256', $prev), $expectedHash)) {
                throw new ConflictException($rel, $prev);
            }
            if ($prev !== null) {
                $doc = $this->withRenameAlias($rel, $prev, $doc);
            }
            $doc = $doc->withMeta(array_merge($doc->meta, ['updated_at' => $this->now()->format('Y-m-d\TH:i:sP')]));

            $this->setPending(true);
            if ($prev !== null) {
                $this->revisions->snapshot($rel, $prev, $by, $reason);
            }
            $hash = $doc->save($abs, $this->runtimeDir);
            $this->indexer->indexFile($rel);
            $this->purger->purgeContent();
            $this->setPending(false);
            return new Saved(true, $hash);
        });
    }

    /**
     * The scheduler's publish: flips a file that still says `scheduled` to `published`, under the
     * same lock and in the same order as write() (snapshot with reason `publish`, atomic replace,
     * index) but without touching `updated_at` or any other key. Returns false, touching
     * nothing, when the file is gone or no longer scheduled (a save got there first). The caller
     * purges the page cache. Throws FrontmatterException when the file no longer parses.
     */
    public function publishScheduled(string $rel, string $by): bool
    {
        $abs = $this->root . '/' . $rel;
        return $this->locked(function () use ($rel, $abs, $by): bool {
            $raw = is_file($abs) ? file_get_contents($abs) : false;
            if ($raw === false) {
                return false;
            }
            $doc = Document::fromString($raw, $rel);
            if (($doc->meta['status'] ?? null) !== 'scheduled') {
                return false;
            }
            $this->revisions->snapshot($rel, $raw, $by, 'publish');
            $doc->withMeta(array_merge($doc->meta, ['status' => 'published']))->save($abs, $this->runtimeDir);
            $this->indexer->indexFile($rel);
            return true;
        });
    }

    /**
     * Removes an author file, with the same ordered steps and lock as a write: the file's text
     * goes into revisions first (reason `delete`), so it can be recovered. $veto runs inside
     * the lock, after the file is known to exist, and returns a refusal message or null; a
     * refusal touches nothing. Only authors can be deleted here.
     *
     * @param \Closure(): ?string $veto
     * @return ?string the refusal message, or null when the file was deleted (or was already gone)
     */
    public function deleteAuthor(string $rel, string $by, \Closure $veto): ?string
    {
        if (preg_match(self::REL, $rel) !== 1 || !str_starts_with($rel, 'authors/')) {
            throw new \InvalidArgumentException("not a deletable author file: $rel");
        }
        $abs = $this->root . '/' . $rel;
        return $this->locked(function () use ($rel, $abs, $by, $veto): ?string {
            if (!is_file($abs)) {
                return null;
            }
            if (($why = $veto()) !== null) {
                return $why;
            }
            $this->setPending(true);
            $this->revisions->snapshot($rel, (string) file_get_contents($abs), $by, 'delete');
            unlink($abs);
            $this->indexer->indexFile($rel);
            $this->purger->purgeContent();
            $this->setPending(false);
            return null;
        });
    }

    /**
     * A live page whose public URL changes (a new slug, or for docs a new section) keeps its old
     * URL: the old path is added to the file's `aliases` list and recorded as a redirect.
     * Works for posts, pages and docs. Drafts have no public URL, so renaming them records nothing.
     */
    private function withRenameAlias(string $rel, string $prevRaw, Document $doc): Document
    {
        if (str_starts_with($rel, 'authors/')) {
            return $doc;
        }
        try {
            $old = Document::fromString($prevRaw, $rel);
        } catch (\Kip\Cms\FrontmatterException) {
            return $doc;
        }
        $from = $this->publicUrl($old);
        $to = $this->publicUrl($doc);
        if (($old->meta['status'] ?? 'draft') === 'draft' || $from === null || $to === null || $from === $to) {
            return $doc;
        }
        $aliases = $doc->meta['aliases'] ?? [];
        $aliases = is_array($aliases) ? array_values(array_filter($aliases, 'is_string')) : [];
        if (!in_array($from, $aliases, true)) {
            $aliases[] = $from;
        }
        $this->recordRedirect($from, $to);
        return $doc->withMeta(array_merge($doc->meta, ['aliases' => $aliases]));
    }

    /** Where the router serves this document, the way the indexer would file it; null without a slug. */
    private function publicUrl(Document $d): ?string
    {
        $slug = $d->slug();
        $type = $d->meta['type'] ?? 'post';
        $docs = is_array($d->meta['docs'] ?? null) ? $d->meta['docs'] : [];
        $section = is_string($docs['section'] ?? null) ? $docs['section'] : '';
        return $slug === '' || !is_string($type) ? null : Redirects::urlFor($type, $slug, $section, $this->urls);
    }

    /**
     * Writes the redirect row inside the save lock, ahead of the file replace. The same row is
     * also derived from the file's `aliases` entry (and from the rename itself) when the index
     * row is updated, so a crash here costs nothing: the next index pass writes it again.
     */
    private function recordRedirect(string $fromPath, string $toPath): void
    {
        try {
            $this->redirects->put($fromPath, $toPath, 301, 'slug renamed', targetIsLive: true);
        } catch (RedirectException) {
            // A refused redirect (a loop, say) must never block saving the page itself.
        }
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function locked(\Closure $work): mixed
    {
        $lock = fopen(Locks::file('kip-save.lock', $this->root, $this->runtimeDir), 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('cannot lock the content directory for a save');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function setPending(bool $on): void
    {
        if ($on) {
            $this->db->prepare('INSERT OR REPLACE INTO cms_meta (k, v) VALUES (?, ?)')->execute([self::PENDING, '1']);
        } else {
            $this->db->prepare('DELETE FROM cms_meta WHERE k = ?')->execute([self::PENDING]);
        }
    }
}
