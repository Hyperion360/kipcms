<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Opens the SQLite index and owns its schema. Content tables are disposable
 * (the Indexer rebuilds them from files); persistent tables hold data that
 * files cannot regenerate and are never touched by a rebuild.
 */
final class ContentDb
{
    /** Rebuilt from files by Indexer::rebuild(). */
    public const DISPOSABLE = ['content_index', 'authors', 'content_tags', 'content_search', 'content_html'];
    /** Never touched by a rebuild. */
    public const PERSISTENT = ['revisions', 'media_index', 'members', 'redirects', 'events', 'gsc_pages', 'gsc_queries'];

    public static function open(string $path): \PDO
    {
        if ($path !== ':memory:' && !is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $db = new \PDO('sqlite:' . $path, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA busy_timeout = 5000');
        if ($path !== ':memory:') {
            $db->exec('PRAGMA journal_mode = WAL');
        }
        return $db;
    }

    /**
     * Fails loudly, with host guidance, when FTS5 is not compiled into this
     * SQLite. Shared hosts link varying builds, so we check instead of assuming.
     */
    public static function probeFts5(\PDO $db, string $module = 'fts5'): void
    {
        try {
            $db->exec("CREATE VIRTUAL TABLE temp.kip_fts_probe USING $module(a)");
            $db->exec('DROP TABLE temp.kip_fts_probe');
        } catch (\PDOException $e) {
            throw new MissingCapabilityException(
                'KIP_E_FTS5_MISSING: this PHP/SQLite build has no FTS5 full-text search module (' . $e->getMessage() . '). '
                . 'Ask your host to enable SQLite FTS5 (most current PHP 8 builds have it; on a VPS use a PHP package built with a recent libsqlite3), '
                . 'or switch to a host that does. KipCMS cannot build its search index without it.',
                0,
                $e,
            );
        }
    }

    public static function migrate(\PDO $db, string $ftsModule = 'fts5'): void
    {
        self::probeFts5($db, $ftsModule);
        $db->exec(self::SCHEMA);
        $db->exec("CREATE VIRTUAL TABLE IF NOT EXISTS content_search USING $ftsModule(title, summary, body)");
    }

    private const SCHEMA = <<<'SQL'
CREATE TABLE IF NOT EXISTS content_index (
  path TEXT PRIMARY KEY,
  type TEXT NOT NULL,
  status TEXT NOT NULL,
  slug TEXT NOT NULL,
  title TEXT NOT NULL,
  summary TEXT NOT NULL DEFAULT '',
  author TEXT NOT NULL DEFAULT '',
  published_at TEXT NOT NULL DEFAULT '',
  published_at_utc TEXT NOT NULL DEFAULT '',
  updated_at TEXT NOT NULL DEFAULT '',
  og_image TEXT NOT NULL DEFAULT '',
  noindex INTEGER NOT NULL DEFAULT 0,
  docs_section TEXT NOT NULL DEFAULT '',
  docs_order INTEGER NOT NULL DEFAULT 0,
  meta TEXT NOT NULL,
  file_hash TEXT NOT NULL,
  file_mtime INTEGER NOT NULL,
  file_size INTEGER NOT NULL DEFAULT 0,
  indexed_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_content_feed ON content_index(type, status, published_at_utc DESC);
CREATE UNIQUE INDEX IF NOT EXISTS idx_content_slug ON content_index(type, slug) WHERE status != 'draft';
CREATE INDEX IF NOT EXISTS idx_content_author ON content_index(author, type, status, published_at_utc DESC);

CREATE TABLE IF NOT EXISTS authors (
  id TEXT PRIMARY KEY,
  name TEXT NOT NULL,
  bio TEXT NOT NULL DEFAULT '',
  url TEXT NOT NULL DEFAULT '',
  avatar TEXT NOT NULL DEFAULT '',
  meta TEXT NOT NULL,
  path TEXT NOT NULL,
  file_hash TEXT NOT NULL,
  file_mtime INTEGER NOT NULL DEFAULT 0,
  file_size INTEGER NOT NULL DEFAULT 0,
  indexed_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS content_tags (tag TEXT NOT NULL, path TEXT NOT NULL, PRIMARY KEY (tag, path));
CREATE INDEX IF NOT EXISTS idx_content_tags_path ON content_tags (path);

CREATE TABLE IF NOT EXISTS content_html (path TEXT PRIMARY KEY, html TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS cms_meta (k TEXT PRIMARY KEY, v TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS revisions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  path TEXT NOT NULL, hash TEXT NOT NULL, body TEXT NOT NULL,
  saved_by TEXT NOT NULL, saved_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_revisions_path ON revisions (path, id DESC);

CREATE TABLE IF NOT EXISTS media_index (
  path TEXT PRIMARY KEY,
  mime TEXT NOT NULL, bytes INTEGER NOT NULL,
  width INTEGER, height INTEGER,
  alt TEXT NOT NULL DEFAULT '',
  uploaded_by TEXT NOT NULL, uploaded_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS members (
  email TEXT PRIMARY KEY, source TEXT NOT NULL DEFAULT '', ip TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS redirects (
  from_path TEXT PRIMARY KEY,
  to_path TEXT NOT NULL,
  status INTEGER NOT NULL DEFAULT 301,
  reason TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ts TEXT NOT NULL, name TEXT NOT NULL, path TEXT NOT NULL,
  component TEXT NOT NULL DEFAULT '', action_id TEXT NOT NULL DEFAULT '',
  scroll_pct INTEGER, context TEXT NOT NULL DEFAULT '{}'
);
CREATE INDEX IF NOT EXISTS idx_events_path_ts ON events (path, ts);

CREATE TABLE IF NOT EXISTS gsc_pages (
  snapshot_date TEXT NOT NULL, path TEXT NOT NULL,
  clicks INTEGER NOT NULL, impressions INTEGER NOT NULL,
  ctr REAL NOT NULL, position REAL NOT NULL,
  PRIMARY KEY (snapshot_date, path)
);

CREATE TABLE IF NOT EXISTS gsc_queries (
  snapshot_date TEXT NOT NULL, query TEXT NOT NULL,
  clicks INTEGER NOT NULL, impressions INTEGER NOT NULL, position REAL NOT NULL,
  PRIMARY KEY (snapshot_date, query)
);
SQL;
}
