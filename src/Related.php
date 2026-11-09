<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Works out each post's related posts and stores them in content_related, so a post page reads
 * them with one join instead of searching every post that shares a tag. Derived from the index.
 */
final class Related
{
    /** Only this many newest posts of a tag can be among a post's related posts (one of them may be the post itself). */
    private const PER_TAG = Query::RELATED + 1;

    /**
     * Rewrites the whole table: the newest other published posts that share any tag, newest first
     * with the path breaking ties. Reads each tag's short list, never every post of a tag.
     */
    public static function refresh(\PDO $db): void
    {
        // Own the transaction when the caller has none, so a crash cannot leave half the table and the inserts share one disk sync.
        $own = !$db->inTransaction();
        if ($own) {
            $db->exec('BEGIN IMMEDIATE');
        }
        try {
            self::rewrite($db);
        } catch (\Throwable $e) {
            if ($own) {
                $db->exec('ROLLBACK');
            }
            throw $e;
        }
        if ($own) {
            $db->exec('COMMIT');
        }
    }

    private static function rewrite(\PDO $db): void
    {
        $db->exec('DELETE FROM content_related');
        $rows = $db->query("SELECT t.tag, t.path, ci.slug, ci.title, ci.published_at_utc
                              FROM content_tags t JOIN content_index ci ON ci.path = t.path
                             WHERE ci.type = 'post' AND ci.status = 'published'
                             ORDER BY ci.published_at_utc DESC, ci.path")->fetchAll(\PDO::FETCH_NUM);
        /** @var array<string, list<array{string, string, string, string}>> $newest tag => its newest posts, in order */
        $newest = [];
        /** @var array<string, list<string>> $tagsOf path => tags */
        $tagsOf = [];
        foreach ($rows as [$tag, $path, $slug, $title, $at]) {
            $tagsOf[$path][] = $tag;
            if (count($newest[$tag] ?? []) < self::PER_TAG) {
                $newest[$tag][] = [$path, $slug, $title, $at];
            }
        }
        $ins = $db->prepare('INSERT INTO content_related (path, rank, slug, title) VALUES (?, ?, ?, ?)');
        foreach ($tagsOf as $path => $tags) {
            $cand = [];
            foreach ($tags as $tag) {
                foreach ($newest[$tag] as $c) {
                    if ($c[0] !== $path) {
                        $cand[$c[0]] = $c;
                    }
                }
            }
            usort($cand, static fn(array $a, array $b): int => [$b[3], $a[0]] <=> [$a[3], $b[0]]);
            foreach (array_slice($cand, 0, Query::RELATED) as $rank => $c) {
                $ins->execute([$path, $rank, $c[1], $c[2]]);
            }
        }
    }
}
