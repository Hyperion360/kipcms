<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Cms\Site\Urls;

/**
 * Persistent redirects: an old path that now answers with a 301 (or 302) to a new one.
 *
 * The table is only consulted on the miss path, after a page lookup finds nothing, so a live
 * page never pays for it and a live page always wins over a redirect from the same path.
 * Rows come from four places: an admin slug rename, the indexer noticing a rename or a file
 * move, the `aliases` list in a file's frontmatter, and the cms:redirect command.
 *
 * Two rules keep the table safe:
 *   - One hop. put(a, b) follows b through existing rows to its final target and stores
 *     that, and any row that pointed at a is rewritten to the new final target. A browser
 *     never follows a chain, and a loop cannot form.
 *   - No self-redirect and no loop. A redirect whose target resolves back to its own source
 *     is refused with a message. The one exception is a target known to be live (a post
 *     renamed back to its old slug): redirects from that path are dropped, since the page is
 *     answering there again.
 *
 * Every write that changes the table purges the page cache, once per batch.
 */
final class Redirects
{
    public const STATUSES = [301, 302, 307, 308];
    public const MAX_PATH = 2000;
    private const MAX_HOPS = 10;

    /** @var \Closure(): int */
    private readonly \Closure $clock;
    private int $batch = 0;
    private bool $dirty = false;

    /**
     * @param CachePurger|null $purger null when the caller purges for itself (the Indexer reports instead)
     * @param (\Closure(): int)|null $clock unix seconds; injectable for tests
     */
    public function __construct(private readonly \PDO $db, private readonly ?CachePurger $purger = null, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * The public URL of a piece of content, as the router serves it. Content whose surface is not
     * mounted still gets its default spelling, so a stored redirect never points at nothing new.
     */
    public static function urlFor(string $type, string $slug, string $docsSection = '', ?Urls $urls = null): string
    {
        $urls ??= new Urls();
        return match ($type) {
            'docs' => $urls->doc($docsSection, $slug) ?? '/docs/' . $docsSection . '/' . $slug,
            'page' => $urls->page($slug) ?? '/' . $slug,
            default => $urls->post($slug) ?? '/blog/' . $slug,
        };
    }

    /**
     * A site path in one canonical spelling: leading slash, no trailing slash (except "/"),
     * no query or fragment, no scheme or host. Null when it is not a plain site path.
     */
    public static function normalize(string $raw): ?string
    {
        $p = trim($raw);
        if ($p === '' || strlen($p) > self::MAX_PATH || $p[0] !== '/' || str_starts_with($p, '//')
            || preg_match('/[\x00-\x20\x7f\\\\?#]/', $p) === 1) {
            return null;
        }
        $p = rtrim($p, '/');
        return $p === '' ? '/' : $p;
    }

    /**
     * The app's not-found hook: a stored redirect for a request no route matched. Reads only
     * (GET and HEAD), one indexed lookup, one hop. Null falls through to the standard 404.
     * This is how a dotted or capitalised legacy path (/old.html, /About) redirects, since the
     * router never hands those to a controller.
     */
    public function response(\Kip\Http\Request $request): ?\Kip\Http\Response
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true)) {
            return null;
        }
        $hit = $this->lookup($request->path);
        return $hit === null ? null : \Kip\Http\Response::redirect($hit['to'], $hit['status']);
    }

    /** @return array{to: string, status: int}|null */
    public function lookup(string $path): ?array
    {
        $p = self::normalize($path);
        if ($p === null) {
            return null;
        }
        $st = $this->db->prepare('SELECT to_path, status FROM redirects WHERE from_path = ?');
        $st->execute([$p]);
        $row = $st->fetch();
        return is_array($row) ? ['to' => (string) $row['to_path'], 'status' => (int) $row['status']] : null;
    }

    /**
     * Stores from -> to, keeping the table single-hop.
     *
     * @param bool $targetIsLive the caller knows the target is a live page, so a redirect that
     *                           used to point away from it is stale and is dropped, not refused as a loop
     * @return bool whether the table changed (an identical row already there changes nothing)
     * @throws RedirectException for a bad path or status, a self-redirect or a loop
     */
    public function put(string $from, string $to, int $status = 301, string $reason = '', bool $targetIsLive = false): bool
    {
        $a = self::normalize($from);
        if ($a === null) {
            throw new RedirectException("'$from' is not a site path: start it with / and leave out the domain, ? and #.");
        }
        $target = trim($to);
        $cut = strcspn($target, '?#');
        $suffix = substr($target, $cut);
        $toPath = self::normalize(substr($target, 0, $cut));
        if ($toPath === null) {
            throw new RedirectException("'$to' is not a site path: start it with / and leave out the domain.");
        }
        if (!in_array($status, self::STATUSES, true)) {
            throw new RedirectException('Status must be one of ' . implode(', ', self::STATUSES) . '.');
        }
        if ($a === '/') {
            throw new RedirectException('The home page cannot be redirected.');
        }
        if ($a === $toPath) {
            throw new RedirectException("$a cannot redirect to itself.");
        }
        if ($suffix !== '' && preg_match('/^[?#][\x21-\x5b\x5d-\x7e]*$/D', $suffix) !== 1) {
            throw new RedirectException("The query or fragment of " . json_encode($to, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . " may only hold printable ASCII with no spaces or backslashes: percent-encode anything else.");
        }
        $changed = false;
        $this->inTransaction(function () use ($a, $toPath, $suffix, $to, $status, $reason, $targetIsLive, &$changed): void {
            if ($targetIsLive) {
                $changed = $this->delete($toPath);
            }
            $final = $this->resolve($toPath);
            if ($final === $a) {
                throw new RedirectException("$a -> $to would loop back to $a.");
            }
            $target = $final === $toPath ? $final . $suffix : $final;
            $changed = $this->upsert($a, $target, $status, $reason) || $changed;
            // Anything that pointed at the old path now points at the final target in one hop.
            $st = $this->db->prepare('UPDATE redirects SET to_path = ? WHERE to_path = ? AND from_path != ?');
            $st->execute([$target, $a, $target]);
            $changed = $st->rowCount() > 0 || $changed;
        });
        if ($changed) {
            $this->purge();
        }
        return $changed;
    }

    public function remove(string $from): bool
    {
        $p = self::normalize($from);
        $gone = $p !== null && $this->delete($p);
        if ($gone) {
            $this->purge();
        }
        return $gone;
    }

    /** @return list<array{from_path: string, to_path: string, status: int, reason: string, created_at: string}> */
    public function all(): array
    {
        /** @var list<array{from_path: string, to_path: string, status: int, reason: string, created_at: string}> */
        return $this->db->query('SELECT from_path, to_path, status, reason, created_at FROM redirects ORDER BY from_path')->fetchAll();
    }

    /** Whether a published page answers at this path right now, which makes a redirect from it unreachable. */
    public function shadowedByLivePage(string $path): bool
    {
        $p = self::normalize($path);
        if ($p === null) {
            return false;
        }
        $parts = explode('/', substr($p, 1));
        [$sql, $args] = match (true) {
            count($parts) === 2 && $parts[0] === 'blog' => ["type = 'post' AND slug = ?", [$parts[1]]],
            count($parts) === 3 && $parts[0] === 'docs' => ["type = 'docs' AND docs_section = ? AND slug = ?", [$parts[1], $parts[2]]],
            count($parts) === 1 => ["type = 'page' AND slug = ?", [$parts[0]]],
            default => [null, []],
        };
        if ($sql === null) {
            return false;
        }
        $st = $this->db->prepare("SELECT 1 FROM content_index WHERE status = 'published' AND $sql");
        $st->execute($args);
        return $st->fetchColumn() !== false;
    }

    /**
     * Applies lines of "from<whitespace>to" (blank lines and # comments are skipped), one
     * purge at the end. A bad line is reported and skipped; the rest still apply.
     *
     * @return array{applied: list<string>, unchanged: int, errors: list<string>, shadowed: list<string>}
     */
    public function bulk(string $text, int $status = 301, string $reason = ''): array
    {
        $out = ['applied' => [], 'unchanged' => 0, 'errors' => [], 'shadowed' => []];
        $this->batch++;
        try {
            foreach (preg_split('/\R/', $text) ?: [] as $i => $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') {
                    continue;
                }
                $fields = preg_split('/\s+/', $line) ?: [];
                if (count($fields) !== 2) {
                    $out['errors'][] = 'line ' . ($i + 1) . ': expected "from<TAB>to", got ' . count($fields) . ' field(s)';
                    continue;
                }
                try {
                    if ($this->put($fields[0], $fields[1], $status, $reason)) {
                        $out['applied'][] = $fields[0] . ' -> ' . $fields[1];
                        if ($this->shadowedByLivePage($fields[0])) {
                            $out['shadowed'][] = $fields[0];
                        }
                    } else {
                        $out['unchanged']++;
                    }
                } catch (RedirectException $e) {
                    $out['errors'][] = 'line ' . ($i + 1) . ': ' . $e->getMessage();
                }
            }
        } finally {
            $this->batch--;
            $this->flush();
        }
        return $out;
    }

    /** Follows existing rows from $path to the end of the chain; stops at a loop or after MAX_HOPS. */
    private function resolve(string $path): string
    {
        $seen = [$path => true];
        $st = $this->db->prepare('SELECT to_path FROM redirects WHERE from_path = ?');
        for ($i = 0; $i < self::MAX_HOPS; $i++) {
            $st->execute([$path]);
            $next = $st->fetchColumn();
            if (!is_string($next)) {
                return $path;
            }
            $nextPath = self::normalize((string) preg_replace('/[?#].*$/', '', $next)) ?? $next;
            if (isset($seen[$nextPath])) {
                return $nextPath;
            }
            $seen[$nextPath] = true;
            $path = $nextPath;
        }
        return $path;
    }

    private function upsert(string $from, string $to, int $status, string $reason): bool
    {
        $st = $this->db->prepare('SELECT to_path, status FROM redirects WHERE from_path = ?');
        $st->execute([$from]);
        $row = $st->fetch();
        if (is_array($row) && $row['to_path'] === $to && (int) $row['status'] === $status) {
            return false;
        }
        $this->db->prepare(
            'INSERT INTO redirects (from_path, to_path, status, reason, created_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(from_path) DO UPDATE SET to_path = excluded.to_path, status = excluded.status, reason = excluded.reason',
        )->execute([$from, $to, $status, $reason, gmdate(Iso8601::UTC_FORMAT, ($this->clock)())]);
        return true;
    }

    /** Runs $work all-or-nothing: a transaction, or a savepoint when the Indexer already holds one. */
    private function inTransaction(\Closure $work): void
    {
        $nested = $this->db->inTransaction();
        // BEGIN IMMEDIATE: take the write lock up front (see Indexer::atomically).
        $this->db->exec($nested ? 'SAVEPOINT redirects_put' : 'BEGIN IMMEDIATE');
        try {
            $work();
            $this->db->exec($nested ? 'RELEASE redirects_put' : 'COMMIT');
        } catch (\Throwable $e) {
            if ($nested) {
                $this->db->exec('ROLLBACK TO redirects_put; RELEASE redirects_put');
            } else {
                try {
                    $this->db->exec('ROLLBACK');
                } catch (\PDOException) {
                    // already rolled back by SQLite
                }
            }
            throw $e;
        }
    }

    private function delete(string $from): bool
    {
        $st = $this->db->prepare('DELETE FROM redirects WHERE from_path = ?');
        $st->execute([$from]);
        return $st->rowCount() > 0;
    }

    private function purge(): void
    {
        $this->dirty = true;
        if ($this->batch === 0) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        if ($this->dirty && $this->batch === 0) {
            $this->dirty = false;
            $this->purger?->purgeAll();
        }
    }
}
