<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Keeps the disposable SQLite index in step with the markdown files.
 * Files are truth; the content hash decides whether a file really changed.
 * The mtime+size shortcut skips reading a file only when it cannot be racy
 * (see isRacy), so a same-second edit is never missed.
 */
final class Indexer
{
    private readonly string $root;
    private readonly Markdown $markdown;
    /** @var \Closure(): int */
    private readonly \Closure $clock;
    private readonly Redirects $redirects;
    /** @var array<string, string> file hash => public URL of a published file that vanished in this pass, to spot a move */
    private array $vanished = [];

    /**
     * @param (\Closure(): int)|null $clock unix seconds; injectable for tests
     */
    public function __construct(private readonly \PDO $db, string $contentDir, ?\Closure $clock = null, ?Markdown $markdown = null)
    {
        $this->root = rtrim($contentDir, '/');
        $this->markdown = $markdown ?? new Markdown();
        $this->clock = $clock ?? static fn(): int => time();
        // No purger: this class reports what it changed (IndexReport) and its caller purges.
        $this->redirects = new Redirects($db, null, $this->clock);
    }

    /** Index (or remove) one file, given its path relative to the content directory. */
    public function indexFile(string $relPath): IndexReport
    {
        $report = new IndexReport();
        $this->vanished = [];
        $this->atomically(function () use ($relPath, $report): void {
            $this->process($relPath, $report);
            $collisions = $this->storedCollisions();
            unset($collisions[$relPath]);
            // a winner that stopped existing no longer blocks anyone
            foreach ($collisions as $loser => $winner) {
                if ($winner === $relPath && !$this->isIndexed($relPath)) {
                    unset($collisions[$loser]);
                }
            }
            $collisions = $report->collisions + $collisions;
            $this->saveCollisions($collisions);
        });
        return $report;
    }

    /**
     * Full stat pass over the tree: deletions first, then every file in path
     * order. Unchanged files cost a stat, not a read; nothing is written when
     * nothing changed.
     */
    public function scanChanged(): IndexReport
    {
        $report = new IndexReport();
        $files = $this->listFiles();
        $this->atomically(function () use ($files, $report): void {
            $present = array_flip($files);
            $known = $this->db->query('SELECT path FROM content_index UNION SELECT path FROM authors')->fetchAll(\PDO::FETCH_COLUMN);
            sort($known, SORT_STRING);
            $this->vanished = [];
            foreach ($known as $path) {
                if (!isset($present[$path])) {
                    $this->rememberVanished($path);
                    $this->removeRows($path);
                    $report->removed[] = $path;
                }
            }
            foreach ($files as $path) {
                $this->process($path, $report);
            }
            $this->vanished = [];
            $this->saveCollisions($report->collisions);
            $this->saveMeta('content_mtime', (string) $this->latestMtime());
        });
        return $report;
    }

    /**
     * Rebuild every disposable table from the files in one transaction.
     * Persistent tables (revisions, media_index, members, redirects, events,
     * gsc_*) are never touched.
     */
    public function rebuild(): IndexReport
    {
        ContentDb::probeFts5($this->db);
        $report = new IndexReport();
        $files = $this->listFiles();
        $this->atomically(function () use ($files, $report): void {
            foreach (ContentDb::DISPOSABLE as $table) {
                $this->db->exec("DELETE FROM $table");
            }
            $this->db->exec("DELETE FROM cms_meta WHERE k = 'collisions'");
            foreach ($files as $path) {
                $this->process($path, $report);
            }
            $this->saveCollisions($report->collisions);
            $this->saveMeta('content_mtime', (string) $this->latestMtime());
        });
        return $report;
    }

    /**
     * Every content document on disk (authors excluded), parsed fresh from
     * the files. Files whose frontmatter does not parse are skipped: the
     * indexer already reports those as errors.
     *
     * @return \Generator<int, Document>
     */
    public function documents(): \Generator
    {
        foreach ($this->listFiles() as $rel) {
            if (str_starts_with($rel, 'authors/')) {
                continue;
            }
            try {
                yield Document::load($this->root . '/' . $rel, $rel);
            } catch (FrontmatterException | \RuntimeException) {
                continue;
            }
        }
    }

    /** Newest file mtime in the tree (unix seconds); cheap "anything changed?" signal. */
    public function latestMtime(): int
    {
        $max = 0;
        foreach ($this->listFiles() as $p) {
            $m = @filemtime($this->root . '/' . $p);
            if ($m !== false && $m > $max) {
                $max = $m;
            }
        }
        return $max;
    }

    /** @return array<string, string> loser path => winner path, as of the last pass */
    public function storedCollisions(): array
    {
        $v = $this->db->query("SELECT v FROM cms_meta WHERE k = 'collisions'")->fetchColumn();
        if (!is_string($v)) {
            return [];
        }
        $d = json_decode($v, true);
        $out = [];
        if (is_array($d)) {
            foreach ($d as $k => $w) {
                if (is_string($w)) {
                    $out[(string) $k] = $w;
                }
            }
        }
        return $out;
    }

    private function process(string $rel, IndexReport $report): void
    {
        $abs = $this->root . '/' . $rel;
        if (!is_file($abs)) {
            $this->rememberVanished($rel);
            if ($this->removeRows($rel)) {
                $report->removed[] = $rel;
            }
            return;
        }
        $isAuthor = str_starts_with($rel, 'authors/');
        $table = $isAuthor ? 'authors' : 'content_index';
        $mtime = (int) filemtime($abs);
        $size = (int) filesize($abs);

        $cols = $isAuthor ? '' : ', type, status, slug, docs_section';
        $st = $this->db->prepare("SELECT file_hash, file_mtime, file_size, indexed_at$cols FROM $table WHERE path = ?");
        $st->execute([$rel]);
        $row = $st->fetch();

        if (is_array($row) && (int) $row['file_mtime'] === $mtime && (int) $row['file_size'] === $size && !$this->isRacy($mtime, (string) $row['indexed_at'])) {
            $report->unchanged++;
            return;
        }

        $raw = file_get_contents($abs);
        if ($raw === false) {
            $report->errors[$rel] = 'could not read file';
            return;
        }
        $hash = hash('sha256', $raw);
        $now = gmdate(Iso8601::UTC_FORMAT, ($this->clock)());

        if (is_array($row) && $row['file_hash'] === $hash) {
            // same bytes: refresh stat info and indexed_at so the file stops being racy
            $this->db->prepare("UPDATE $table SET file_mtime = ?, file_size = ?, indexed_at = ? WHERE path = ?")->execute([$mtime, $size, $now, $rel]);
            $report->unchanged++;
            return;
        }

        try {
            $doc = Document::fromString($raw, $rel);
        } catch (FrontmatterException $e) {
            $report->errors[$rel] = $e->getMessage();
            return;
        }

        if ($isAuthor) {
            $this->writeAuthor($rel, $doc, $hash, $mtime, $size, $now);
            $report->indexed[] = $rel;
            return;
        }

        $type = $doc->meta['type'] ?? 'post';
        $status = $doc->meta['status'] ?? 'draft';
        if (!is_string($type) || !in_array($type, Validator::TYPES, true)) {
            $report->errors[$rel] = 'KIP_E_TYPE_INVALID: type must be one of post, page, docs';
            return;
        }
        if (!is_string($status) || !in_array($status, Validator::STATUSES, true)) {
            $report->errors[$rel] = 'KIP_E_STATUS_INVALID: status must be one of draft, scheduled, published';
            return;
        }
        $slug = $doc->slug();
        if ($slug === '') {
            $slug = Document::slugify(preg_replace('/^\d{4}-\d{2}-\d{2}-/', '', pathinfo($rel, PATHINFO_FILENAME)) ?? '');
        }

        if ($status !== 'draft') {
            $st = $this->db->prepare("SELECT path FROM content_index WHERE type = ? AND slug = ? AND status != 'draft' AND path != ?");
            $st->execute([$type, $slug, $rel]);
            $holder = $st->fetchColumn();
            if (is_string($holder)) {
                if (strcmp($holder, $rel) < 0) {
                    // an earlier path already holds the slug: this file loses and stays unindexed
                    if ($this->removeRows($rel)) {
                        $report->removed[] = $rel;
                    }
                    $report->collisions[$rel] = $holder;
                    return;
                }
                $this->removeRows($holder);
                $report->collisions[$holder] = $rel;
            }
        }

        $this->writeContent($rel, $doc, $type, $status, $slug, $hash, $mtime, $size, $now);
        $report->indexed[] = $rel;
        $this->recordRedirects($report, is_array($row) ? $row : null, $doc, $type, $status, $slug, $hash);
    }

    /**
     * The three ways a published page's URL can change, and the redirects each leaves behind:
     * the same file with a new slug, section or type; the same bytes at a new path (a move,
     * seen in scanChanged when the old path vanished in the same pass); and the file's own
     * `aliases` list. Only published pages have a URL, so drafts and scheduled pages record nothing.
     *
     * @param array<string, mixed>|null $before the index row as it was, null for a new file
     */
    private function recordRedirects(IndexReport $report, ?array $before, Document $doc, string $type, string $status, string $slug, string $hash): void
    {
        if ($status !== 'published') {
            return;
        }
        $docs = is_array($doc->meta['docs'] ?? null) ? $doc->meta['docs'] : [];
        $section = is_string($docs['section'] ?? null) ? $docs['section'] : '';
        $url = Redirects::urlFor($type, $slug, $section);
        $note = static function (IndexReport $r, string $from, string $to): void {
            $r->redirects[$from] = $to;
        };
        $old = null;
        if ($before !== null && ($before['status'] ?? '') === 'published') {
            $old = Redirects::urlFor((string) $before['type'], (string) $before['slug'], (string) ($before['docs_section'] ?? ''));
        } elseif ($before === null && isset($this->vanished[$hash])) {
            $old = $this->vanished[$hash];
        }
        $candidates = [];
        if ($old !== null && $old !== $url) {
            $candidates[$old] = 'slug renamed';
        }
        $aliases = is_array($doc->meta['aliases'] ?? null) ? $doc->meta['aliases'] : [];
        foreach ($aliases as $alias) {
            if (is_string($alias)) {
                $candidates[Redirects::normalize($alias) ?? ''] ??= 'alias';
            }
        }
        foreach ($candidates as $from => $reason) {
            if ($from === '' || $from === $url) {
                continue;
            }
            try {
                if ($this->redirects->put($from, $url, 301, $reason, targetIsLive: true)) {
                    $note($report, $from, $url);
                }
            } catch (RedirectException) {
                continue;
            }
        }
    }

    /** Before a vanished published file's rows are deleted, remember its URL under its content hash. */
    private function rememberVanished(string $path): void
    {
        $st = $this->db->prepare("SELECT type, slug, docs_section, file_hash FROM content_index WHERE path = ? AND status = 'published'");
        $st->execute([$path]);
        $row = $st->fetch();
        if (is_array($row)) {
            $this->vanished[(string) $row['file_hash']] = Redirects::urlFor((string) $row['type'], (string) $row['slug'], (string) ($row['docs_section'] ?? ''));
        }
    }

    private function writeContent(string $rel, Document $d, string $type, string $status, string $slug, string $hash, int $mtime, int $size, string $now): void
    {
        $m = $d->meta;
        $str = static fn(mixed $v): string => is_string($v) ? $v : (is_int($v) || is_float($v) ? (string) $v : '');
        $published = $str($m['published_at'] ?? null);
        $docs = is_array($m['docs'] ?? null) ? $m['docs'] : [];
        $title = $str($m['title'] ?? null);
        $summary = $str($m['summary'] ?? null);
        $this->db->prepare(
            'INSERT INTO content_index (path, type, status, slug, title, summary, author, published_at, published_at_utc, updated_at, og_image, noindex, docs_section, docs_order, meta, file_hash, file_mtime, file_size, indexed_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON CONFLICT(path) DO UPDATE SET type=excluded.type, status=excluded.status, slug=excluded.slug, title=excluded.title, summary=excluded.summary, author=excluded.author,
               published_at=excluded.published_at, published_at_utc=excluded.published_at_utc, updated_at=excluded.updated_at, og_image=excluded.og_image, noindex=excluded.noindex,
               docs_section=excluded.docs_section, docs_order=excluded.docs_order, meta=excluded.meta, file_hash=excluded.file_hash, file_mtime=excluded.file_mtime,
               file_size=excluded.file_size, indexed_at=excluded.indexed_at',
        )->execute([
            $rel, $type, $status, $slug, $title, $summary, $str($m['author'] ?? null), $published,
            $published === '' ? '' : (Iso8601::toUtc($published) ?? ''), $str($m['updated_at'] ?? null), $str($m['og_image'] ?? null),
            ($m['noindex'] ?? false) === true ? 1 : 0, $str($docs['section'] ?? null), is_int($docs['order'] ?? null) ? $docs['order'] : 0,
            $this->json($m), $hash, $mtime, $size, $now,
        ]);
        $rowid = (int) $this->db->query('SELECT rowid FROM content_index WHERE path = ' . $this->db->quote($rel))->fetchColumn();

        $this->db->prepare('DELETE FROM content_tags WHERE path = ?')->execute([$rel]);
        $tags = is_array($m['tags'] ?? null) ? $m['tags'] : [];
        $ins = $this->db->prepare('INSERT OR IGNORE INTO content_tags (tag, path) VALUES (?, ?)');
        foreach ($tags as $t) {
            if (is_string($t) && $t !== '') {
                $ins->execute([$t, $rel]);
            }
        }
        $this->db->prepare('INSERT OR REPLACE INTO content_html (path, html) VALUES (?, ?)')->execute([$rel, $this->markdown->render($d->body)]);
        $this->db->prepare('DELETE FROM content_search WHERE rowid = ?')->execute([$rowid]);
        $this->db->prepare('INSERT INTO content_search (rowid, title, summary, body) VALUES (?, ?, ?, ?)')
            ->execute([$rowid, $title, $summary, $this->markdown->plainText($d->body)]);
    }

    private function writeAuthor(string $rel, Document $d, string $hash, int $mtime, int $size, string $now): void
    {
        $m = $d->meta;
        $str = static fn(mixed $v): string => is_string($v) ? $v : '';
        $this->db->prepare(
            'INSERT INTO authors (id, name, bio, url, avatar, meta, path, file_hash, file_mtime, file_size, indexed_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)
             ON CONFLICT(id) DO UPDATE SET name=excluded.name, bio=excluded.bio, url=excluded.url, avatar=excluded.avatar, meta=excluded.meta,
               path=excluded.path, file_hash=excluded.file_hash, file_mtime=excluded.file_mtime, file_size=excluded.file_size, indexed_at=excluded.indexed_at',
        )->execute([
            pathinfo($rel, PATHINFO_FILENAME), $str($m['name'] ?? null), $str($m['bio'] ?? null), $str($m['url'] ?? null), $str($m['avatar'] ?? null),
            $this->json($m), $rel, $hash, $mtime, $size, $now,
        ]);
    }

    /** Delete every derived row for a path. @return bool whether anything was there */
    private function removeRows(string $path): bool
    {
        $st = $this->db->prepare('SELECT rowid FROM content_index WHERE path = ?');
        $st->execute([$path]);
        $rowid = $st->fetchColumn();
        $had = false;
        if ($rowid !== false) {
            $this->db->prepare('DELETE FROM content_search WHERE rowid = ?')->execute([$rowid]);
            $had = true;
        }
        foreach (['content_index', 'content_tags', 'content_html', 'authors'] as $t) {
            $s = $this->db->prepare("DELETE FROM $t WHERE path = ?");
            $s->execute([$path]);
            $had = $had || $s->rowCount() > 0;
        }
        return $had;
    }

    private function isIndexed(string $path): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM content_index WHERE path = ?');
        $st->execute([$path]);
        return $st->fetchColumn() !== false;
    }

    /**
     * Git's "racy" rule: a file modified at or just after the second we last
     * indexed it may have changed again within the same mtime tick with the
     * same size, so the stat shortcut cannot be trusted and the hash decides.
     */
    private function isRacy(int $mtime, string $indexedAt): bool
    {
        $t = strtotime($indexedAt);
        return $t === false || $mtime >= $t - 1;
    }

    /** @return list<string> relative .md paths in strcmp order */
    private function listFiles(): array
    {
        if (!is_dir($this->root)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isFile() && strtolower($f->getExtension()) === 'md' && !str_starts_with($f->getFilename(), '.')) {
                $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($this->root) + 1));
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /** @param array<string, string> $collisions */
    private function saveCollisions(array $collisions): void
    {
        ksort($collisions, SORT_STRING);
        $json = $this->json($collisions);
        if ($collisions === []) {
            $this->db->exec("DELETE FROM cms_meta WHERE k = 'collisions'");
            return;
        }
        $this->saveMeta('collisions', $json);
    }

    private function saveMeta(string $k, string $v): void
    {
        $st = $this->db->prepare('SELECT v FROM cms_meta WHERE k = ?');
        $st->execute([$k]);
        if ($st->fetchColumn() === $v) {
            return;
        }
        $this->db->prepare('INSERT INTO cms_meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, $v]);
    }

    /** @param array<mixed> $data */
    private function json(array $data): string
    {
        if ($data === []) {
            return '{}';
        }
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    private function atomically(\Closure $fn): void
    {
        if ($this->db->inTransaction()) {
            $fn();
            return;
        }
        // IMMEDIATE takes the write lock now. A deferred transaction reads first and fails with
        // 'database is locked' on its first write if another process committed in between.
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $fn();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $this->db->exec('ROLLBACK');
            } catch (\PDOException) {
                // already rolled back by SQLite
            }
            throw $e;
        }
    }
}
