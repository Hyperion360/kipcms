<?php
declare(strict_types=1);

namespace Kip\Cms;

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
    ) {
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(array $config): self
    {
        $pdo = ContentDb::open(substr((string) $config['db']['dsn'], strlen('sqlite:')));
        ContentDb::migrate($pdo);
        $content = (string) $config['content_dir'];
        return new self($pdo, new Indexer($pdo, $content), CachePurger::fromConfig($config), new Settings($content));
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

    public function reindex(): IndexReport
    {
        $report = $this->indexer->rebuild();
        $this->purger->purgeContent();
        $this->purger->syncSettings($this->db, $this->settings);
        return $report;
    }
}
