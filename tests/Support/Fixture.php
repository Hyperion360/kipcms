<?php
declare(strict_types=1);

namespace Kip\Cms\Tests\Support;

use Kip\Cms\ContentDb;
use Kip\Cms\IndexReport;
use Kip\Cms\Indexer;

/**
 * A throwaway site on disk: content/, a SQLite index, and a page-cache file,
 * all under one temp directory. Real files, never :memory:, because the app
 * and the tests open separate connections to the same database.
 */
final class Fixture
{
    public readonly string $root;
    public readonly string $content;
    public readonly string $data;
    public readonly string $media;
    /** Far future, so fixture mtimes are never "racy" for the indexer. */
    public int $clock = 1_900_000_000;
    private ?\PDO $pdo = null;

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/kip-site-' . bin2hex(random_bytes(6));
        $this->content = $this->root . '/content';
        $this->data = $this->root . '/data';
        $this->media = $this->root . '/media';
        mkdir($this->content, 0775, true);
        mkdir($this->data, 0775, true);
    }

    /**
     * App config pointing at this fixture; pass false to run without a page cache.
     * $extra is merged over the defaults (rate_limit, upload mover, ...).
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public function config(bool $cache = true, array $extra = []): array
    {
        $config = [
            'env' => 'prod',
            'db' => ['dsn' => 'sqlite:' . $this->data . '/cms.sqlite'],
            'content_dir' => $this->content,
            'data_dir' => $this->data,
            'media_dir' => $this->media,
            // move_uploaded_file() refuses files PHP did not receive over HTTP, so tests rename instead.
            'media_mover' => static fn(string $tmp, string $dest): bool => rename($tmp, $dest),
            'app_dir' => dirname(__DIR__, 2) . '/demo/app',
            'views' => dirname(__DIR__, 2) . '/demo/app/views',
            'controller_namespace' => 'App\\Controllers\\',
        ];
        if ($cache) {
            $config['cache_db'] = ['dsn' => 'sqlite:' . $this->data . '/cache.sqlite', 'ttl_seconds' => 86400, 'max_pages' => 500];
        }
        return $extra + $config;
    }

    /** @param array<string, mixed> $extra */
    public function app(bool $cache = true, array $extra = []): \Kip\App
    {
        $boot = require dirname(__DIR__, 2) . '/demo/app/boot.php';
        return $boot($this->config($cache, $extra));
    }

    public function cleanup(): void
    {
        $this->pdo = null;
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function write(string $rel, string $raw, int $mtime = 1_700_000_000): void
    {
        $abs = $this->content . '/' . $rel;
        if (!is_dir(dirname($abs))) {
            mkdir(dirname($abs), 0775, true);
        }
        file_put_contents($abs, $raw);
        touch($abs, $mtime);
    }

    public function pdo(): \PDO
    {
        if ($this->pdo === null) {
            $this->pdo = ContentDb::open($this->data . '/cms.sqlite');
            ContentDb::migrate($this->pdo);
        }
        return $this->pdo;
    }

    /** Inserts a login row with a real password hash (so TestClient::actingAs seeds the epoch); returns its id. */
    public function user(string $email, bool $admin, string $password = 'secret-pass'): int
    {
        $st = $this->pdo()->prepare('INSERT INTO users (email, password_hash, is_admin) VALUES (?, ?, ?)');
        $st->execute([$email, password_hash($password, PASSWORD_DEFAULT), $admin ? 1 : 0]);
        return (int) $this->pdo()->lastInsertId();
    }

    public function indexer(): Indexer
    {
        return new Indexer($this->pdo(), $this->content, fn(): int => $this->clock);
    }

    public function reindex(): IndexReport
    {
        return $this->indexer()->rebuild();
    }

    public function post(string $title, string $publishedAt, string $extra = '', string $body = "Body of the post.\n", string $status = 'published'): string
    {
        return "---\ntitle: $title\nstatus: $status\npublished_at: $publishedAt\nauthor: danilo\nsummary: About $title\n$extra---\n$body";
    }

    /** A small but complete tree: posts, tags, authors, a page, drafts, scheduled content, docs. */
    public function seed(): void
    {
        $this->write('settings.json', json_encode(['name' => 'Demo Site', 'description' => 'A demo.', 'base_url' => 'https://example.test'], JSON_THROW_ON_ERROR));
        $this->write('authors/danilo.md', "---\nname: Danilo\nbio: Writes things\nurl: https://example.com\n---\nAbout.\n");
        $this->write('authors/quiet.md', "---\nname: Quiet One\n---\nNo posts.\n");
        $this->write('posts/2026-10-27-alpha.md', $this->post('Alpha', '2026-10-27T09:00:00Z', "tags: [cms, seo]\n", "# Heading\n\nHello **world** with a searchable zebra.\n"));
        $this->write('posts/2026-10-28-beta.md', $this->post('Beta', '2026-10-28T09:00:00Z', "tags: [cms]\n", "Second post about caching.\n"));
        $this->write('posts/2026-10-29-gamma.md', $this->post('Gamma', '2026-10-29T09:00:00Z', "tags: [seo, cms]\n", "Third post about <script>alert(1)</script> markup.\n"));
        $this->write('posts/2026-10-30-draft.md', $this->post('Secret Draft', '2026-10-30T09:00:00Z', "tags: [cms]\n", "Never public.\n", 'draft'));
        $this->write('posts/2026-12-01-later.md', $this->post('Coming Later', '2026-12-01T09:00:00Z', "tags: [cms]\n", "Not yet.\n", 'scheduled'));
        $this->write('pages/about.md', "---\ntitle: About\ntype: page\nstatus: published\nsummary: About this site\n---\nAbout page with a zebra.\n");
        $this->write('pages/hidden.md', "---\ntitle: Hidden Page\ntype: page\nstatus: draft\n---\nHidden.\n");
        $this->write('docs/guide/01-install.md', "---\ntitle: Install\ntype: docs\nstatus: published\nsummary: How to install\ndocs:\n  section: guide\n  order: 1\n---\nRun composer install.\n");
        $this->write('docs/guide/02-config.md', "---\ntitle: Configure\nslug: config\ntype: docs\nstatus: published\nsummary: How to configure\ndocs:\n  section: guide\n  order: 2\n---\nEdit the config file, zebra optional.\n");
        $this->write('docs/reference/cli.md', "---\ntitle: CLI\ntype: docs\nstatus: published\nsummary: Commands\ndocs:\n  section: reference\n  order: 1\n---\nCommands list.\n");
        $this->write('docs/reference/api.md', "---\ntitle: Files Format\nslug: api\ntype: docs\nstatus: published\nsummary: Unordered page\ndocs:\n  section: reference\n---\nNo order here.\n");
    }
}
