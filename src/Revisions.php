<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Version history for content files. Each row holds the whole file text (frontmatter and body)
 * exactly as it was on disk just before an admin write replaced it, so restoring a row is a
 * byte-for-byte round trip. The table is persistent: a rebuild of the index never touches it.
 *
 * Rules: a snapshot is skipped when the newest row for that file already holds the same bytes
 * (a retry after a crash, or a double submit, adds nothing), and only the newest CAP rows per
 * file are kept. The reason tag says which action replaced the file: save, publish, restore,
 * overwrite (an admin saved over an edit made elsewhere, after reviewing the conflict) or delete.
 */
final class Revisions
{
    public const CAP = 25;
    public const REASONS = ['save', 'publish', 'restore', 'overwrite', 'delete'];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param (\Closure(): int)|null $clock unix seconds */
    public function __construct(private readonly \PDO $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /** Returns false when the snapshot was skipped as a duplicate of the newest one. */
    public function snapshot(string $path, string $raw, string $savedBy, string $reason): bool
    {
        if (!in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException("unknown revision reason '$reason'");
        }
        $hash = hash('sha256', $raw);
        $st = $this->db->prepare('SELECT hash FROM revisions WHERE path = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$path]);
        if ($st->fetchColumn() === $hash) {
            return false;
        }
        $this->db->prepare('INSERT INTO revisions (path, hash, body, saved_by, saved_at, reason) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$path, $hash, $raw, $savedBy, gmdate(Iso8601::UTC_FORMAT, ($this->clock)()), $reason]);
        $this->db->prepare('DELETE FROM revisions WHERE path = ? AND id NOT IN (SELECT id FROM revisions WHERE path = ? ORDER BY id DESC LIMIT ' . self::CAP . ')')
            ->execute([$path, $path]);
        return true;
    }

    /** @return list<array{id: int, hash: string, saved_by: string, saved_at: string, reason: string}> newest first, without the text */
    public function history(string $path): array
    {
        $st = $this->db->prepare('SELECT id, hash, saved_by, saved_at, reason FROM revisions WHERE path = ? ORDER BY id DESC');
        $st->execute([$path]);
        /** @var list<array{id: int, hash: string, saved_by: string, saved_at: string, reason: string}> */
        return array_map(static fn(array $r): array => ['id' => (int) $r['id']] + $r, $st->fetchAll());
    }

    /** The stored file text for one revision of this path, or null. */
    public function text(string $path, int $id): ?string
    {
        $st = $this->db->prepare('SELECT body FROM revisions WHERE path = ? AND id = ?');
        $st->execute([$path, $id]);
        $body = $st->fetchColumn();
        return is_string($body) ? $body : null;
    }
}
