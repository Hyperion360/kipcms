<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * The numbers behind the admin Content Performance panel: for each published page the Search
 * Console data knows about, clicks in the latest 28 days against the 28 days before, joined to
 * the index so a result can be narrowed by how the page was made, its series, or a tag.
 *
 * "Latest" is the newest stored snapshot, not today's date, so a stalled import still shows its
 * last good picture instead of an empty screen (the status banner says how stale it is).
 */
final class Performance
{
    public const WINDOW_DAYS = 28;
    public const LIMIT = 25;

    /** The public URL path of an index row, the same shape the sitemap and Search Console use. */
    private const URL = "CASE ci.type WHEN 'post' THEN '/blog/' || ci.slug WHEN 'page' THEN '/' || ci.slug WHEN 'docs' THEN '/docs/' || ci.docs_section || '/' || ci.slug END";

    public function __construct(private readonly \PDO $db)
    {
    }

    /**
     * @param array{method?: string, series?: string, tag?: string} $filters
     * @return array{movers: list<array<string, mixed>>, decliners: list<array<string, mixed>>, anchor: string|null}
     */
    public function movers(array $filters = []): array
    {
        $anchor = $this->db->query('SELECT MAX(snapshot_date) FROM gsc_pages')->fetchColumn();
        if (!is_string($anchor)) {
            return ['movers' => [], 'decliners' => [], 'anchor' => null];
        }
        $where = '';
        $args = [];
        if (($filters['method'] ?? '') !== '') {
            $where .= " AND json_extract(ci.meta, '$.content_creation_method') = :method";
            $args[':method'] = $filters['method'];
        }
        if (($filters['series'] ?? '') !== '') {
            $where .= " AND json_extract(ci.meta, '$.series') = :series";
            $args[':series'] = $filters['series'];
        }
        if (($filters['tag'] ?? '') !== '') {
            $where .= ' AND EXISTS (SELECT 1 FROM content_tags t WHERE t.path = ci.path AND t.tag = :tag)';
            $args[':tag'] = $filters['tag'];
        }
        $w = self::WINDOW_DAYS;
        $sql = "WITH agg AS (
                  SELECT path,
                    SUM(CASE WHEN snapshot_date > date(:anchor, '-$w days') THEN clicks ELSE 0 END) AS clicks_now,
                    SUM(CASE WHEN snapshot_date <= date(:anchor, '-$w days') THEN clicks ELSE 0 END) AS clicks_before,
                    SUM(CASE WHEN snapshot_date > date(:anchor, '-$w days') THEN impressions ELSE 0 END) AS impressions_now,
                    SUM(CASE WHEN snapshot_date > date(:anchor, '-$w days') THEN position * impressions ELSE 0 END) AS pos_weight
                  FROM gsc_pages
                  WHERE snapshot_date > date(:anchor, '-" . (2 * $w) . " days') AND snapshot_date <= :anchor
                  GROUP BY path
                )
                SELECT ci.title, ci.path AS file, " . self::URL . " AS url,
                  json_extract(ci.meta, '$.content_creation_method') AS method,
                  json_extract(ci.meta, '$.series') AS series,
                  agg.clicks_now, agg.clicks_before, agg.clicks_now - agg.clicks_before AS delta,
                  agg.impressions_now,
                  CASE WHEN agg.impressions_now > 0 THEN agg.pos_weight / agg.impressions_now ELSE NULL END AS position
                FROM agg JOIN content_index ci ON " . self::URL . " = agg.path
                WHERE ci.status = 'published'$where";
        $base = [':anchor' => $anchor] + $args;
        return [
            'movers' => $this->run("$sql AND agg.clicks_now - agg.clicks_before > 0 ORDER BY delta DESC, ci.path LIMIT " . self::LIMIT, $base),
            'decliners' => $this->run("$sql AND agg.clicks_now - agg.clicks_before < 0 ORDER BY delta ASC, ci.path LIMIT " . self::LIMIT, $base),
            'anchor' => $anchor,
        ];
    }

    /** @return array{methods: list<string>, series: list<string>, tags: list<string>} the values a filter can take */
    public function options(): array
    {
        $col = fn(string $sql): array => array_values(array_filter(array_map('strval', $this->db->query($sql)->fetchAll(\PDO::FETCH_COLUMN)), static fn(string $v): bool => $v !== ''));
        return [
            'methods' => $col("SELECT DISTINCT json_extract(meta, '$.content_creation_method') FROM content_index WHERE status = 'published' ORDER BY 1"),
            'series' => $col("SELECT DISTINCT json_extract(meta, '$.series') FROM content_index WHERE status = 'published' ORDER BY 1"),
            'tags' => $col('SELECT DISTINCT t.tag FROM content_tags t JOIN content_index ci ON ci.path = t.path WHERE ci.status = \'published\' ORDER BY 1'),
        ];
    }

    /**
     * Import health: the newest stored date, the last recorded failure, and how many days behind
     * yesterday (UTC) the data is.
     *
     * @return array{watermark: string|null, error: array{at: string, date: string, message: string}|null, behind_days: int|null}
     */
    public function status(string $yesterday): array
    {
        $db = $this->db;
        $get = static function (string $key) use ($db): ?string {
            $st = $db->prepare('SELECT v FROM cms_meta WHERE k = ?');
            $st->execute([$key]);
            $v = $st->fetchColumn();
            return is_string($v) ? $v : null;
        };
        $mark = $get(Gsc::WATERMARK);
        $mark = $mark !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $mark) === 1 ? $mark : null;
        $raw = $get(Gsc::ERROR);
        $err = $raw === null ? null : json_decode($raw, true);
        $error = is_array($err) && is_string($err['at'] ?? null) && is_string($err['date'] ?? null) && is_string($err['message'] ?? null)
            ? ['at' => $err['at'], 'date' => $err['date'], 'message' => $err['message']] : null;
        $behind = $mark === null ? null : max(0, (int) ((strtotime($yesterday) - strtotime($mark)) / 86400));
        return ['watermark' => $mark, 'error' => $error, 'behind_days' => $behind];
    }

    /**
     * @param array<string, string> $params
     * @return list<array<string, mixed>>
     */
    private function run(string $sql, array $params): array
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        /** @var list<array<string, mixed>> */
        return $st->fetchAll();
    }
}
