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
    public const DISPOSABLE = ['content_index', 'authors', 'content_tags', 'content_search', 'content_html', 'content_related'];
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
        $hadRelated = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'content_related'")->fetchColumn() !== false;
        $hadContent = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'content_index'")->fetchColumn() !== false;
        $db->exec(self::SCHEMA);
        if ($hadContent && !$hadRelated) {
            // A database made before related posts were stored: blank the stamps so the next scan re-reads every file and fills them in.
            $db->exec("UPDATE content_index SET file_hash = '', file_mtime = 0");
        }
        self::upgrade($db);
        $db->exec("CREATE VIRTUAL TABLE IF NOT EXISTS content_search USING $ftsModule(title, summary, body)");
    }

    /** Adds columns that CREATE TABLE IF NOT EXISTS cannot add to a database made by an older build. */
    private static function upgrade(\PDO $db): void
    {
        $content = array_column($db->query('PRAGMA table_info(content_index)')->fetchAll(), 'name');
        if (!in_array('body_hash', $content, true)) {
            $db->exec("ALTER TABLE content_index ADD COLUMN body_hash TEXT NOT NULL DEFAULT ''");
            // Rows made before the column existed have no body hash. Blank the file hash and stamp so the
            // next scan re-reads each file and fills it in; a same-bytes pass would leave it empty.
            $db->exec("UPDATE content_index SET file_hash = '', file_mtime = 0");
        }
        // The listing queries sort by date then path. With path in the index they read rows already in order,
        // with no temporary sort; an index made before that has to be dropped and rebuilt, since IF NOT EXISTS keeps the old one.
        foreach (['idx_content_feed' => 'content_index(type, status, published_at_utc DESC, path)', 'idx_content_author' => 'content_index(author, type, status, published_at_utc DESC, path)'] as $name => $on) {
            $have = array_column($db->query("PRAGMA index_info($name)")->fetchAll(), 'name');
            if ($have !== [] && !in_array('path', $have, true)) {
                $db->exec("DROP INDEX $name");
                $db->exec("CREATE INDEX $name ON $on");
            }
        }
        $cols = array_column($db->query('PRAGMA table_info(revisions)')->fetchAll(), 'name');
        if (!in_array('reason', $cols, true)) {
            $db->exec("ALTER TABLE revisions ADD COLUMN reason TEXT NOT NULL DEFAULT 'save'");
        }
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
  body_hash TEXT NOT NULL DEFAULT '',
  indexed_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_content_feed ON content_index(type, status, published_at_utc DESC, path);
CREATE UNIQUE INDEX IF NOT EXISTS idx_content_slug ON content_index(type, slug) WHERE status != 'draft';
CREATE INDEX IF NOT EXISTS idx_content_author ON content_index(author, type, status, published_at_utc DESC, path);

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
-- The up-to-three related posts for each post, worked out by the indexer so a post page reads them
-- with a LEFT JOIN instead of searching every post that shares a tag. Derived from the files; rebuilt with the rest.
CREATE TABLE IF NOT EXISTS content_related (
  path TEXT NOT NULL,
  rank INTEGER NOT NULL,
  slug TEXT NOT NULL,
  title TEXT NOT NULL,
  PRIMARY KEY (path, rank)
) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS cms_meta (k TEXT PRIMARY KEY, v TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS revisions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  path TEXT NOT NULL, hash TEXT NOT NULL, body TEXT NOT NULL,
  saved_by TEXT NOT NULL, saved_at TEXT NOT NULL,
  reason TEXT NOT NULL DEFAULT 'save'
);
CREATE INDEX IF NOT EXISTS idx_revisions_path ON revisions (path, id DESC);

-- Login for the admin: the shape the framework's Auth class expects (users and
-- login_attempts with its kind column and time indexes). Kept outside PERSISTENT
-- because they are framework tables, not CMS content; a rebuild never touches them.
CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  email TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  is_admin INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS login_attempts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  email TEXT NOT NULL,
  ip TEXT NOT NULL,
  attempted_at TEXT NOT NULL,
  kind TEXT NOT NULL DEFAULT 'login'
);
CREATE INDEX IF NOT EXISTS idx_login_attempts_email_time ON login_attempts (email, julianday(attempted_at));
CREATE INDEX IF NOT EXISTS idx_login_attempts_ip_time ON login_attempts (ip, julianday(attempted_at));
CREATE INDEX IF NOT EXISTS idx_login_attempts_time ON login_attempts (julianday(attempted_at));

-- The framework's fixed-window limiter counts here (Kip\RateLimit). Same shape as its own migration.
CREATE TABLE IF NOT EXISTS rate_limits (
  prefix TEXT NOT NULL,
  ip TEXT NOT NULL,
  window_start INTEGER NOT NULL,
  hits INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (prefix, ip, window_start)
);
CREATE INDEX IF NOT EXISTS idx_rate_limits_window ON rate_limits (window_start);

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
CREATE INDEX IF NOT EXISTS idx_members_created ON members (created_at);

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
CREATE INDEX IF NOT EXISTS idx_events_ts ON events (ts);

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
