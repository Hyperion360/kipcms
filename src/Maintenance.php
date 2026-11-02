<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Cms\Site\Urls;

/**
 * The work behind `bin/kip cms:reindex`. A full rebuild rewrites every
 * content table through a raw PDO, so the page cache is purged here by hand.
 */
final class Maintenance
{
    public function __construct(
        private readonly \PDO $db,
        private readonly Indexer $indexer,
        private readonly CachePurger $purger,
        private readonly Settings $settings,
        private readonly Urls $urls = new Urls(),
    ) {
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(array $config): self
    {
        $pdo = ContentDb::open(substr((string) $config['db']['dsn'], strlen('sqlite:')));
        ContentDb::migrate($pdo);
        $content = (string) $config['content_dir'];
        $urls = Urls::fromConfig($config);
        return new self($pdo, new Indexer($pdo, $content, null, null, $urls), CachePurger::fromConfig($config), Settings::fromConfig($config), $urls);
    }

    /**
     * The publish gate run over every file on disk, as reindex output: the
     * same violations (code, file:line, hint) the admin and `cms:validate`
     * would show. Call after reindex(), so author references resolve against
     * the fresh index. It reports; it never blocks or changes anything.
     */
    public function validate(?\DateTimeImmutable $now = null): ValidationReport
    {
        return (new Validator($this->db))->validateAll($this->indexer->documents(), $now);
    }

    /**
     * Non-blocking notes after validation: search_term_targets that Search Console has never
     * reported a query for. They never change the validate exit code.
     *
     * @return list<string>
     */
    public function notes(): array
    {
        return (new Performance($this->db, $this->urls))->unresolvedTargets();
    }

    /**
     * Reindex, then clear the whole page cache. For a deploy: a changed template, config or route
     * map alters pages that no content write touched, so the narrow purge reindex() does is not enough.
     */
    public function deploy(): IndexReport
    {
        $report = $this->reindex();
        $this->purger->purgeAll();
        return $report;
    }

    public function reindex(): IndexReport
    {
        $report = $this->indexer->rebuild();
        $this->purger->purgeContent();
        $this->purger->syncSettings($this->db, $this->settings);
        return $report;
    }
}
