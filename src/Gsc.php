<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Cms\Site\Urls;

/**
 * The nightly Search Console snapshot.
 *
 * A snapshot is one calendar day of page and query numbers, stored under that date. Writing a
 * date replaces whatever was stored for it, in one transaction, so running the command twice, or
 * re-running after a partial failure, never double counts. A watermark row records the newest
 * date that fully landed. A failure is recorded next to it and thrown: the CLI exits non-zero
 * and the admin panel shows the error and how far behind the data is. Nothing is skipped quietly.
 */
final class Gsc
{
    public const WATERMARK = 'gsc_watermark';
    public const ERROR = 'gsc_error';
    /** A catch-up run after an outage fetches at most this many missed days. */
    public const MAX_CATCH_UP = 7;

    /** @var \Closure(): int */
    private readonly \Closure $clock;
    private readonly Urls $urls;

    /** @param (\Closure(): int)|null $clock unix seconds; injectable for tests */
    public function __construct(
        private readonly \PDO $db,
        private readonly GscSource $source,
        private readonly string $baseUrl = '',
        ?\Closure $clock = null,
        ?Urls $urls = null,
    ) {
        $this->clock = $clock ?? static fn(): int => time();
        $this->urls = $urls ?? new Urls();
    }

    /**
     * The real importer for an app config: reads gsc.credentials_file and gsc.site_url.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(\PDO $db, array $config): self
    {
        $g = is_array($config['gsc'] ?? null) ? $config['gsc'] : [];
        $source = new GscApiSource(new StreamGscTransport(), (string) ($g['credentials_file'] ?? ''), (string) ($g['site_url'] ?? ''));
        $settings = is_string($config['content_dir'] ?? null) ? (new Settings($config['content_dir']))->baseUrl() : '';
        return new self($db, $source, $settings, null, Urls::fromConfig($config));
    }

    /**
     * Fetches one date, or every day since the watermark up to yesterday (UTC) when none is given.
     *
     * @return array<string, array{pages: int, queries: int}> rows stored per date
     * @throws GscException after recording the failure
     */
    public function fetch(?string $date = null): array
    {
        $dates = $date === null ? $this->missingDates() : [$this->validDate($date)];
        $done = [];
        foreach ($dates as $d) {
            try {
                $data = $this->source->day($d);
                $done[$d] = $this->store($d, $data);
            } catch (GscException $e) {
                $this->recordError($d, $e->getMessage());
                $mark = $this->watermark();
                throw new GscException(sprintf('%s (date %s; last good snapshot: %s)', $e->getMessage(), $d, $mark ?? 'none yet'), 0, $e);
            }
        }
        return $done;
    }

    /** @return array{watermark: string|null, error: array{at: string, date: string, message: string}|null, behind_days: int|null} */
    public function status(): array
    {
        return (new Performance($this->db, $this->urls))->status($this->yesterday());
    }

    /** @return list<string> */
    private function missingDates(): array
    {
        $yesterday = $this->yesterday();
        $mark = $this->watermark();
        if ($mark === null) {
            return [$yesterday];
        }
        $out = [];
        for ($d = new \DateTimeImmutable($mark . ' +1 day'); $d->format('Y-m-d') <= $yesterday; $d = $d->modify('+1 day')) {
            $out[] = $d->format('Y-m-d');
        }
        $out = array_slice($out, -self::MAX_CATCH_UP);
        // Nothing missing still means "refresh yesterday": the numbers for a day settle after the first pull.
        return $out === [] ? [$yesterday] : $out;
    }

    /**
     * @param array{pages: list<array{url: string, clicks: int, impressions: int, ctr: float, position: float}>, queries: list<array{query: string, clicks: int, impressions: int, position: float}>} $data
     * @return array{pages: int, queries: int}
     */
    private function store(string $date, array $data): array
    {
        $host = (string) parse_url($this->baseUrl, PHP_URL_HOST);
        $pages = [];
        foreach ($data['pages'] as $p) {
            $path = self::pathOf($p['url'], $host);
            if ($path === null) {
                continue;
            }
            // Two URLs can reduce to one path (a trailing slash, a query string): their numbers add up.
            $cur = $pages[$path] ?? ['clicks' => 0, 'impressions' => 0, 'pos' => 0.0];
            $pages[$path] = ['clicks' => $cur['clicks'] + $p['clicks'], 'impressions' => $cur['impressions'] + $p['impressions'], 'pos' => $cur['pos'] + $p['position'] * max(1, $p['impressions'])];
        }
        $queries = [];
        foreach ($data['queries'] as $q) {
            $text = mb_substr(trim($q['query']), 0, 500);
            if ($text !== '') {
                $cur = $queries[$text] ?? ['clicks' => 0, 'impressions' => 0, 'pos' => 0.0];
                $queries[$text] = ['clicks' => $cur['clicks'] + $q['clicks'], 'impressions' => $cur['impressions'] + $q['impressions'], 'pos' => $cur['pos'] + $q['position'] * max(1, $q['impressions'])];
            }
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM gsc_pages WHERE snapshot_date = ?')->execute([$date]);
            $this->db->prepare('DELETE FROM gsc_queries WHERE snapshot_date = ?')->execute([$date]);
            $ip = $this->db->prepare('INSERT INTO gsc_pages (snapshot_date, path, clicks, impressions, ctr, position) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($pages as $path => $v) {
                $w = max(1, $v['impressions']);
                $ip->execute([$date, $path, $v['clicks'], $v['impressions'], $v['impressions'] > 0 ? $v['clicks'] / $v['impressions'] : 0.0, $v['pos'] / $w]);
            }
            $iq = $this->db->prepare('INSERT INTO gsc_queries (snapshot_date, query, clicks, impressions, position) VALUES (?, ?, ?, ?, ?)');
            foreach ($queries as $text => $v) {
                $iq->execute([$date, (string) $text, $v['clicks'], $v['impressions'], $v['pos'] / max(1, $v['impressions'])]);
            }
            $mark = $this->watermark();
            if ($mark === null || $date > $mark) {
                $this->setMeta(self::WATERMARK, $date);
            }
            $err = $this->status()['error'];
            if ($err !== null && $err['date'] <= (string) $this->watermark()) {
                $this->db->prepare('DELETE FROM cms_meta WHERE k = ?')->execute([self::ERROR]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['pages' => count($pages), 'queries' => count($queries)];
    }

    /** The site path of a Search Console URL, or null for another host or something that is not a plain path. */
    public static function pathOf(string $url, string $host = ''): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || !isset($parts['host'])) {
            return null;
        }
        if ($host !== '' && strcasecmp($parts['host'], $host) !== 0) {
            return null;
        }
        return Redirects::normalize($parts['path'] ?? '/');
    }

    private function recordError(string $date, string $message): void
    {
        $this->setMeta(self::ERROR, json_encode(['at' => gmdate(Iso8601::UTC_FORMAT, ($this->clock)()), 'date' => $date, 'message' => $message], JSON_THROW_ON_ERROR));
    }

    private function yesterday(): string
    {
        return gmdate('Y-m-d', ($this->clock)() - 86400);
    }

    private function validDate(string $d): string
    {
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $d);
        if ($dt === false || $dt->format('Y-m-d') !== $d) {
            throw new GscException("KIP_E_GSC_DATE: \"$d\" is not a date. Use YYYY-MM-DD.");
        }
        return $d;
    }

    private function watermark(): ?string
    {
        $v = $this->meta(self::WATERMARK);
        return $v !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) === 1 ? $v : null;
    }

    private function meta(string $key): ?string
    {
        $st = $this->db->prepare('SELECT v FROM cms_meta WHERE k = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return is_string($v) ? $v : null;
    }

    private function setMeta(string $key, string $value): void
    {
        $this->db->prepare('INSERT OR REPLACE INTO cms_meta (k, v) VALUES (?, ?)')->execute([$key, $value]);
    }
}
