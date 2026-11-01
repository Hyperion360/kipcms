<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Cache\PageCache;
use Kip\Database;

/**
 * Explicit page-cache invalidation for work done outside a web request.
 *
 * The framework purges on its own only when a write goes through
 * Kip\Database during an HTTP request. The Indexer and the Tick write through
 * a raw PDO (CLI, lazy tick, external edits), so they never trip that tap and
 * must call this class instead. With no cache configured every method is a
 * no-op.
 */
final class CachePurger
{
    private function __construct(private readonly ?Database $db, private readonly ?PageCache $cache)
    {
    }

    /** @param array<string, mixed> $config the app config; reads cache_db.dsn, ttl_seconds, max_pages */
    public static function fromConfig(array $config): self
    {
        $c = $config['cache_db'] ?? null;
        if (!is_array($c) || !isset($c['dsn'])) {
            return new self(null, null);
        }
        $db = new Database((string) $c['dsn']);
        return new self($db, new PageCache($db, (int) ($c['ttl_seconds'] ?? 3600), (int) ($c['max_pages'] ?? PageCache::DEFAULT_MAX_PAGES)));
    }

    public static function none(): self
    {
        return new self(null, null);
    }

    /** @param list<string> $tables */
    public function purgeTables(array $tables): void
    {
        $this->cache?->purgeByTables($tables);
    }

    /** Drops every content table's pages. Called after any index change. */
    public function purgeContent(): void
    {
        $this->purgeTables(ContentDb::DISPOSABLE);
    }

    /**
     * Drops every cached page. A page that read no table has no tag to purge
     * by (an empty search form still shows the site name), so a site-wide
     * setting change clears the store itself.
     */
    public function purgeAll(): void
    {
        if ($this->db === null) {
            return;
        }
        $this->db->begin();
        try {
            $this->db->query('DELETE FROM page_tags');
            $this->db->query('DELETE FROM pages');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Purges content pages when an index pass changed anything. */
    public function afterIndex(IndexReport $report): bool
    {
        if ($report->indexed === [] && $report->removed === [] && $report->redirects === []) {
            return false;
        }
        $this->purgeContent();
        if ($report->redirects !== []) {
            // An old URL that used to be a cached page is not tagged to any table that changed.
            $this->purgeAll();
        }
        return true;
    }

    /**
     * Compares settings.json against the hash stored at the last check and
     * clears the whole cache when it differs. The first sighting on a fresh
     * index stores the hash and purges too, because the pages cached before
     * it could have been rendered from any earlier settings.
     */
    public function syncSettings(\PDO $pdo, Settings $settings): bool
    {
        $now = $settings->hash();
        $stmt = $pdo->prepare("SELECT v FROM cms_meta WHERE k = 'settings_hash'");
        $stmt->execute();
        $then = $stmt->fetchColumn();
        if ($then === $now) {
            return false;
        }
        $pdo->prepare("INSERT OR REPLACE INTO cms_meta (k, v) VALUES ('settings_hash', ?)")->execute([$now]);
        $this->purgeAll();
        return true;
    }
}
