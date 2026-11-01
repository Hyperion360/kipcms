<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Database;

/**
 * The public site's reads: one SELECT per page, always. Related posts, tags
 * and the docs sidebar fold into the row as json_group_array columns, the
 * same technique as the framework blog demo. Every statement is built by a
 * pure static *Sql() method returning [sql, params], so tests can run EXPLAIN
 * QUERY PLAN on exactly what production executes.
 *
 * Reads go through Kip\Database so the framework tags each cached page with
 * the tables it read; any write to those tables then purges it.
 *
 * Two SQLite details shape the WHERE clauses:
 * - idx_content_slug is a partial index (WHERE status != 'draft'). The planner
 *   only picks it when the query repeats that predicate verbatim, so lookups
 *   by slug carry `status != 'draft'` next to `status = 'published'`.
 * - json_group_array has no ORDER BY, so ordered folds go through a LIMITed
 *   derived table, and CROSS JOIN pins the join order to start at the
 *   narrowest table.
 */
final class Query
{
    public const PER_PAGE = 10;
    public const RELATED = 3;
    public const SEARCH_LIMIT = 20;
    public const RSS_LIMIT = 20;

    private const LIST_COLUMNS = 'ci.slug, ci.title, ci.summary, ci.author, a.name AS author_name, ci.published_at, ci.published_at_utc';

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{0: string, 1: list<mixed>} */
    public static function postSql(string $slug): array
    {
        $related = self::RELATED;
        return [
            "SELECT ci.path, ci.slug, ci.title, ci.summary, ci.author, a.name AS author_name, ci.published_at, ci.published_at_utc,
                    ci.updated_at, ci.og_image, ci.noindex, ci.meta, a.bio AS author_bio, a.url AS author_url, a.meta AS author_meta, h.html,
                    (SELECT json_group_array(json_object('slug', rel.slug, 'title', rel.title))
                       FROM (SELECT r.slug, r.title
                               FROM content_tags t1
                               CROSS JOIN content_tags t2 ON t2.tag = t1.tag
                               CROSS JOIN content_index r ON r.path = t2.path
                              WHERE t1.path = ci.path AND r.path != ci.path AND r.type = 'post' AND r.status = 'published'
                              GROUP BY r.path
                              ORDER BY r.published_at_utc DESC, r.path
                              LIMIT $related) rel) AS related_json
               FROM content_index ci
               JOIN content_html h ON h.path = ci.path
               LEFT JOIN authors a ON a.id = ci.author
              WHERE ci.type = 'post' AND ci.slug = ? AND ci.status != 'draft' AND ci.status = 'published'",
            [$slug],
        ];
    }

    /** @return array{0: string, 1: list<mixed>} */
    public static function pageSql(string $slug): array
    {
        return [
            "SELECT ci.path, ci.slug, ci.title, ci.summary, ci.published_at_utc, ci.updated_at, ci.og_image, ci.noindex, ci.meta, h.html
               FROM content_index ci
               JOIN content_html h ON h.path = ci.path
              WHERE ci.type = 'page' AND ci.slug = ? AND ci.status != 'draft' AND ci.status = 'published'",
            [$slug],
        ];
    }

    /** @return array{0: string, 1: list<mixed>} */
    public static function feedSql(int $page): array
    {
        $cols = self::LIST_COLUMNS;
        return [
            "SELECT $cols
               FROM content_index ci
               LEFT JOIN authors a ON a.id = ci.author
              WHERE ci.type = 'post' AND ci.status = 'published'
              ORDER BY ci.published_at_utc DESC, ci.path
              LIMIT ? OFFSET ?",
            [self::PER_PAGE + 1, (max(1, $page) - 1) * self::PER_PAGE],
        ];
    }

    /**
     * Every public, indexable URL's inputs in one statement: content rows plus
     * the tag and author listings that have at least one indexable post. The
     * content leg searches idx_content_feed; the other two read each row of
     * their index once, which a full enumeration cannot avoid.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public static function sitemapSql(): array
    {
        return [
            "SELECT 'content' AS kind, type AS a, slug AS b, docs_section AS c, updated_at AS lastmod, published_at_utc AS pub
               FROM content_index
              WHERE type IN ('post', 'page', 'docs') AND status = 'published' AND noindex = 0
             UNION ALL
             SELECT 'tag', t.tag, '', '', '', MAX(ci.published_at_utc)
               FROM content_tags t
               CROSS JOIN content_index ci ON ci.path = t.path
              WHERE ci.type = 'post' AND ci.status = 'published' AND ci.noindex = 0
              GROUP BY t.tag
             UNION ALL
             SELECT 'author', author, '', '', '', MAX(published_at_utc)
               FROM content_index
              WHERE type = 'post' AND status = 'published' AND noindex = 0 AND author != ''
              GROUP BY author",
            [],
        ];
    }

    /**
     * The newest indexable posts with their full body, for the RSS feed.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public static function rssSql(int $limit = self::RSS_LIMIT): array
    {
        return [
            "SELECT ci.slug, ci.title, ci.summary, a.name AS author_name, ci.published_at_utc, h.html
               FROM content_index ci
               JOIN content_html h ON h.path = ci.path
               LEFT JOIN authors a ON a.id = ci.author
              WHERE ci.type = 'post' AND ci.status = 'published' AND ci.noindex = 0
              ORDER BY ci.published_at_utc DESC, ci.path
              LIMIT ?",
            [$limit],
        ];
    }

    /** @return array{0: string, 1: list<mixed>} */
    public static function tagSql(string $tag, int $page): array
    {
        $cols = self::LIST_COLUMNS;
        return [
            "SELECT $cols
               FROM content_tags t
               CROSS JOIN content_index ci ON ci.path = t.path
               LEFT JOIN authors a ON a.id = ci.author
              WHERE t.tag = ? AND ci.type = 'post' AND ci.status = 'published'
              ORDER BY ci.published_at_utc DESC, ci.path
              LIMIT ? OFFSET ?",
            [$tag, self::PER_PAGE + 1, (max(1, $page) - 1) * self::PER_PAGE],
        ];
    }

    /** @return array{0: string, 1: list<mixed>} */
    public static function authorSql(string $id, int $page): array
    {
        return [
            "SELECT a.id, a.name, a.bio, a.url, a.avatar, a.meta,
                    (SELECT json_group_array(json_object('slug', p.slug, 'title', p.title, 'summary', p.summary, 'published_at', p.published_at))
                       FROM (SELECT c.slug, c.title, c.summary, c.published_at
                               FROM content_index c
                              WHERE c.author = a.id AND c.type = 'post' AND c.status = 'published'
                              ORDER BY c.published_at_utc DESC, c.path
                              LIMIT ? OFFSET ?) p) AS posts_json
               FROM authors a
              WHERE a.id = ?",
            [self::PER_PAGE + 1, (max(1, $page) - 1) * self::PER_PAGE, $id],
        ];
    }

    /**
     * One docs page plus the whole sidebar. The order key comes from the
     * frontmatter JSON so a page with no `docs.order` stays distinguishable
     * from `order: 0`.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public static function docsPageSql(string $section, string $slug): array
    {
        return [
            "SELECT ci.path, ci.slug, ci.title, ci.summary, ci.docs_section, ci.published_at_utc, ci.updated_at, ci.og_image, ci.noindex, ci.meta, h.html,
                    (" . self::sidebarFold() . ") AS sidebar_json
               FROM content_index ci
               JOIN content_html h ON h.path = ci.path
              WHERE ci.type = 'docs' AND ci.slug = ? AND ci.status != 'draft' AND ci.status = 'published' AND ci.docs_section = ?",
            [$slug, $section],
        ];
    }

    /** @return array{0: string, 1: list<mixed>} */
    public static function docsSidebarSql(): array
    {
        return ['SELECT (' . self::sidebarFold() . ') AS sidebar_json', []];
    }

    private static function sidebarFold(): string
    {
        return "SELECT json_group_array(json_object('slug', d.slug, 'title', d.title, 'section', d.docs_section, 'order', d.ord))
                  FROM (SELECT slug, title, docs_section, json_extract(meta, '\$.docs.order') AS ord
                          FROM content_index
                         WHERE type = 'docs' AND status = 'published'
                         ORDER BY docs_section, docs_order, slug) d";
    }

    /**
     * Full-text search. Terms are quoted one by one, so punctuation in user
     * input can never reach the FTS5 query grammar. The snippet delimiters are
     * private-use characters, swapped for <mark> only after the text has been
     * escaped (see Search::mark).
     *
     * @return array{0: string, 1: list<mixed>}|null null when the term has no searchable words
     */
    public static function searchSql(string $term, ?string $type = null): ?array
    {
        $match = Search::matchExpression($term);
        if ($match === null) {
            return null;
        }
        $params = [$match];
        $typeClause = '';
        if ($type !== null) {
            $typeClause = ' AND ci.type = ?';
            $params[] = $type;
        }
        $params[] = self::SEARCH_LIMIT;
        $open = Search::MARK_OPEN;
        $close = Search::MARK_CLOSE;
        return [
            "SELECT ci.type, ci.slug, ci.title, ci.docs_section,
                    snippet(content_search, 2, '$open', '$close', '...', 24) AS snippet
               FROM content_search
               CROSS JOIN content_index ci ON ci.rowid = content_search.rowid
              WHERE content_search MATCH ? AND ci.status = 'published'$typeClause
              ORDER BY bm25(content_search, 10.0, 4.0, 1.0), ci.path
              LIMIT ?",
            $params,
        ];
    }

    /** @return array<string, mixed>|null */
    public function post(string $slug): ?array
    {
        $row = $this->db->one(...self::postSql($slug));
        if ($row === null) {
            return null;
        }
        $row['related'] = self::decodeList($row['related_json'] ?? null);
        $row['tags'] = self::tagsOf($row['meta'] ?? null);
        return $row;
    }

    /** @return array<string, mixed>|null */
    public function page(string $slug): ?array
    {
        return $this->db->one(...self::pageSql($slug));
    }

    /** @return list<array<string, mixed>> */
    public function sitemapRows(): array
    {
        return $this->db->all(...self::sitemapSql());
    }

    /** @return list<array<string, mixed>> */
    public function rssPosts(): array
    {
        return $this->db->all(...self::rssSql());
    }

    /** @return array{posts: list<array<string, mixed>>, hasNext: bool} */
    public function feed(int $page = 1): array
    {
        return self::paged($this->db->all(...self::feedSql($page)));
    }

    /** @return array{posts: list<array<string, mixed>>, hasNext: bool} */
    public function tag(string $tag, int $page = 1): array
    {
        return self::paged($this->db->all(...self::tagSql($tag, $page)));
    }

    /** @return array<string, mixed>|null the author row with `posts` and `hasNext`, or null when no such author */
    public function author(string $id, int $page = 1): ?array
    {
        $row = $this->db->one(...self::authorSql($id, $page));
        if ($row === null) {
            return null;
        }
        $paged = self::paged(self::decodeList($row['posts_json'] ?? null));
        $row['posts'] = $paged['posts'];
        $row['hasNext'] = $paged['hasNext'];
        $row['meta'] = self::decodeMap($row['meta'] ?? null);
        return $row;
    }

    /** @return array<string, mixed>|null the docs row with `sidebar` (DocsNav input), or null */
    public function docsPage(string $section, string $slug): ?array
    {
        $row = $this->db->one(...self::docsPageSql($section, $slug));
        if ($row === null) {
            return null;
        }
        $row['sidebar'] = self::decodeList($row['sidebar_json'] ?? null);
        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function docsSidebar(): array
    {
        $row = $this->db->one(...self::docsSidebarSql());
        return self::decodeList($row['sidebar_json'] ?? null);
    }

    /** @return list<array<string, mixed>> */
    public function search(string $term, ?string $type = null): array
    {
        $q = self::searchSql($term, $type);
        return $q === null ? [] : $this->db->all(...$q);
    }

    /**
     * @param list<array<string, mixed>> $rows fetched with a PER_PAGE + 1 limit
     * @return array{posts: list<array<string, mixed>>, hasNext: bool}
     */
    private static function paged(array $rows): array
    {
        return ['posts' => array_slice($rows, 0, self::PER_PAGE), 'hasNext' => count($rows) > self::PER_PAGE];
    }

    /** @return list<array<string, mixed>> */
    private static function decodeList(mixed $json): array
    {
        $d = is_string($json) ? json_decode($json, true, flags: JSON_INVALID_UTF8_SUBSTITUTE) : null;
        $out = [];
        foreach (is_array($d) ? $d : [] as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private static function decodeMap(mixed $json): array
    {
        $d = is_string($json) ? json_decode($json, true, flags: JSON_INVALID_UTF8_SUBSTITUTE) : null;
        return is_array($d) ? $d : [];
    }

    /** @return list<string> */
    private static function tagsOf(mixed $metaJson): array
    {
        $tags = self::decodeMap($metaJson)['tags'] ?? [];
        return array_values(array_filter(is_array($tags) ? $tags : [], 'is_string'));
    }
}
