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

    public function reindex(): IndexReport
    {
        $report = $this->indexer->rebuild();
        $this->purger->purgeContent();
        $this->purger->syncSettings($this->db, $this->settings);
        return $report;
    }
}
