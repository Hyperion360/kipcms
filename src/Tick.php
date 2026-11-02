<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Cms\Site\Urls;

/**
 * The CMS's clock. Runs from the CLI (`cms:tick`) or lazily from the front
 * controller, once per minute, and does three jobs:
 *
 * 1. Scan: re-index files edited outside the CMS (the drift scan).
 * 2. Flip: publish scheduled posts whose time has come, by rewriting the
 *    file's status (files stay the source of truth) and re-indexing it.
 * 3. Purge: clear the page cache when anything above changed, or when
 *    settings.json did.
 *
 * A file that cannot be parsed never stops a tick. The scan and the flip record it in
 * TickReport::$errors and carry on with the rest. If that file was already indexed, its old
 * index row is kept (the site keeps serving the last good version, and a scheduled row stays
 * scheduled and is retried, and reported again, on every tick) until the file is fixed or
 * deleted. The CLI prints the errors to STDERR; the lazy front-controller path error_logs them.
 *
 * It writes through a raw PDO, so the framework's write-to-purge tap never
 * sees it; every purge here is explicit (see CachePurger).
 *
 * The lazy entry point must run BEFORE App::handle(): a warm page cache
 * answers inside handle() without running any controller, so a tick placed
 * in a controller would never fire for cached pages.
 */
final class Tick
{
    private const WATERMARK = 'tick_minute';

    private readonly string $root;
    private readonly Admin\Saver $saver;
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param (\Closure(): int)|null $clock unix seconds; injectable for tests */
    public function __construct(
        private readonly \PDO $db,
        private readonly Indexer $indexer,
        string $contentDir,
        private readonly CachePurger $purger,
        private readonly Settings $settings,
        ?\Closure $clock = null,
        ?Urls $urls = null,
        private readonly string $runtimeDir = '',
    ) {
        $this->root = rtrim($contentDir, '/');
        $this->clock = $clock ?? static fn(): int => time();
        $this->saver = new Admin\Saver($db, $indexer, $purger, new Revisions($db, $this->clock), $settings, $contentDir, $this->clock, $urls, $runtimeDir);
    }

    /**
     * Wires a Tick from the app config (db.dsn, content_dir, cache_db).
     *
     * @param array<string, mixed> $config
     * @param (\Closure(): int)|null $clock
     */
    public static function fromConfig(array $config, ?\Closure $clock = null): self
    {
        $pdo = ContentDb::open(substr((string) $config['db']['dsn'], strlen('sqlite:')));
        ContentDb::migrate($pdo);
        $content = (string) $config['content_dir'];
        $urls = Urls::fromConfig($config);
        return new self($pdo, new Indexer($pdo, $content, $clock, null, $urls), $content, CachePurger::fromConfig($config), Settings::fromConfig($config), $clock, $urls, Locks::runtimeDir($config));
    }

    /** Runs at most once per wall-clock minute. A cheap read when nothing is due. */
    public function lazy(): TickReport
    {
        if ($this->watermark() === $this->minute()) {
            return new TickReport();
        }
        return $this->tick(recheck: true);
    }

    /** Runs now, regardless of the watermark. */
    public function run(): TickReport
    {
        return $this->tick(recheck: false);
    }

    private function tick(bool $recheck): TickReport
    {
        $report = new TickReport();
        $lock = @fopen(Locks::file('kip-tick.lock', $this->root, $this->runtimeDir), 'c');
        if ($lock === false) {
            return $report;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return $report;
            }
            // Another request may have ticked between our watermark read and the lock.
            if ($recheck && $this->watermark() === $this->minute()) {
                return $report;
            }
            $report->ran = true;
            $scan = $this->indexer->scanChanged();
            $report->drift = [...$scan->indexed, ...$scan->removed];
            $report->errors = $scan->errors;
            $changed = $report->drift !== [];
            // An admin save that crashed after indexing but before purging leaves this mark.
            $pending = $this->purgePending();
            $changed = $changed || $pending;

            foreach ($this->due() as $rel) {
                try {
                    if ($this->flip($rel)) {
                        $report->flipped[] = $rel;
                        $changed = true;
                    }
                } catch (FrontmatterException $e) {
                    // One hand-broken file must not stop the others from publishing.
                    $report->errors[$rel] = $e->getMessage();
                }
            }
            $report->settingsChanged = $this->purger->syncSettings($this->db, $this->settings);
            if ($scan->redirects !== []) {
                // A new redirect row can change what any path answers, including pages no content table tags.
                $this->purger->purgeAll();
            } elseif ($changed) {
                $this->purger->purgeContent();
            }
            if ($pending) {
                $this->db->prepare('DELETE FROM cms_meta WHERE k = ?')->execute([Admin\Saver::PENDING]);
            }
            // The CLI run only: the lazy per-minute tick must not scan the events table.
            $report->eventsPruned = $recheck ? 0 : (new Analytics($this->db, $this->clock))->prune();
            $report->purged = $changed || $report->settingsChanged;
            // Written last: a crash above leaves the watermark stale, so the next request retries.
            $this->setWatermark($this->minute());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $report;
    }

    /** @return list<string> */
    private function due(): array
    {
        $now = gmdate(Iso8601::UTC_FORMAT, ($this->clock)());
        $stmt = $this->db->prepare("SELECT path FROM content_index WHERE status = 'scheduled' AND published_at_utc != '' AND published_at_utc <= ? ORDER BY published_at_utc, path");
        $stmt->execute([$now]);
        /** @var list<string> */
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Only flips when the file itself still says scheduled; the file wins over a stale index row.
     * Goes through the Saver, so it takes the same lock as an admin save and leaves a 'publish'
     * revision of the scheduled text. Throws FrontmatterException for a file that no longer parses.
     */
    private function flip(string $rel): bool
    {
        return $this->saver->publishScheduled($rel, 'tick');
    }

    private function purgePending(): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM cms_meta WHERE k = ?');
        $st->execute([Admin\Saver::PENDING]);
        return $st->fetchColumn() !== false;
    }

    private function minute(): int
    {
        return intdiv(($this->clock)(), 60);
    }

    private function watermark(): ?int
    {
        $v = $this->db->query("SELECT v FROM cms_meta WHERE k = '" . self::WATERMARK . "'")->fetchColumn();
        return is_string($v) && ctype_digit($v) ? (int) $v : null;
    }

    private function setWatermark(int $minute): void
    {
        $this->db->prepare('INSERT OR REPLACE INTO cms_meta (k, v) VALUES (?, ?)')->execute([self::WATERMARK, (string) $minute]);
    }
}
