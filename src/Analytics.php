<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * The opt-in analytics beacon: the one script this CMS can ship, and its intake.
 *
 * Three jobs, all pure or table-local so tests need no browser:
 *   - pageContext() builds the metadata object from the index row the server already fetched,
 *     so what the beacon reports is authoritative and never typed by hand in the browser.
 *   - snippet() renders the single inline script around that context. No cookies, no
 *     fingerprinting, no third parties; a visitor who sends Do Not Track or Global Privacy
 *     Control is never measured.
 *   - record() validates a posted event strictly and appends it to the persistent events table.
 *     The client address is not stored.
 *
 * Nothing on a public page depends on the script: it only reports.
 */
final class Analytics
{
    public const ENDPOINT = '/cms/events';
    public const NAMES = ['pageView', 'pageScroll', 'componentImpression', 'componentAction'];
    public const MAX_BODY = 4096;
    public const RETENTION_DAYS = 180;
    /** New events accepted per UTC day, across all visitors. 0 turns the cap off. */
    public const DEFAULT_DAILY_CAP = 50000;

    private const SCALAR_KEYS = ['title', 'slug', 'path', 'canonical', 'content_creation_method', 'series', 'author', 'published_at', 'updated_at'];
    private const LIST_KEYS = ['tags', 'jsonld_types'];
    private const MAX_TEXT = 300;
    private const MAX_LIST = 50;
    private const ID = '/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D';

    /** @param (\Closure(): int)|null $clock unix seconds; injectable for tests */
    public function __construct(private readonly \PDO $db, private readonly ?\Closure $clock = null, private readonly int $dailyCap = self::DEFAULT_DAILY_CAP)
    {
    }

    /**
     * The metadata for one public page. $row is the content_index row (with its html) a controller
     * already holds; a page with no row (home, tag, search) gets only its title and address.
     *
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    public static function pageContext(?array $row, string $path, string $baseUrl, string $fallbackTitle, string $kind = ''): array
    {
        $canonical = $baseUrl === '' ? '' : rtrim($baseUrl, '/') . ($path === '/' ? '/' : $path);
        if ($row === null) {
            return ['title' => $fallbackTitle, 'path' => $path, 'canonical' => $canonical];
        }
        $meta = json_decode(is_string($row['meta'] ?? null) ? $row['meta'] : '', true);
        $meta = is_array($meta) ? $meta : [];
        $type = is_string($meta['schema_type'] ?? null) && preg_match('/^[A-Z][A-Za-z]{1,40}$/D', $meta['schema_type']) === 1 ? $meta['schema_type'] : null;
        $jsonld = match ($kind) {
            'post' => [$type ?? 'BlogPosting', 'BreadcrumbList'],
            'docs' => [$type ?? 'TechArticle', 'BreadcrumbList'],
            default => ['WebPage', 'BreadcrumbList'],
        };
        $html = is_string($row['html'] ?? null) ? $row['html'] : '';
        $words = is_int($meta['word_count'] ?? null) ? $meta['word_count'] : self::wordCount($html);
        $tags = is_array($meta['tags'] ?? null) ? array_values(array_filter($meta['tags'], 'is_string')) : [];
        return [
            'title' => self::text($row, 'title'),
            'slug' => self::text($row, 'slug'),
            'path' => $path,
            'canonical' => $canonical,
            'content_creation_method' => is_string($meta['content_creation_method'] ?? null) ? $meta['content_creation_method'] : '',
            'series' => is_string($meta['series'] ?? null) ? $meta['series'] : '',
            'tags' => $tags,
            'author' => self::text($row, 'author'),
            'word_count' => $words,
            'jsonld_types' => $jsonld,
            'published_at' => self::text($row, 'published_at_utc'),
            'updated_at' => self::text($row, 'updated_at'),
        ];
    }

    public static function wordCount(string $html): int
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'-]*/u', $text) ?: 0;
    }

    /**
     * The inline script. The context is embedded as a JSON literal whose angle brackets, ampersands
     * and quotes are all \u-escaped, so no title or tag can close the tag or break the string.
     *
     * @param array<string, mixed> $context
     * @param string $endpoint where the script posts its events (the events route of the mounted site)
     */
    public static function snippet(array $context, string $endpoint = self::ENDPOINT): string
    {
        $json = json_encode($context, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $url = json_encode($endpoint, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return "  <script>\n" . strtr(self::SCRIPT, ['__CONTEXT__' => $json, '__URL__' => $url]) . "  </script>\n";
    }

    private const SCRIPT = <<<'JS'
(function () {
  if (navigator.doNotTrack === '1' || navigator.globalPrivacyControl) return;
  var ctx = __CONTEXT__, url = __URL__;
  function send(name, extra) {
    var b = { name: name, path: ctx.path };
    for (var k in extra) b[k] = extra[k];
    try {
      fetch(url, { method: 'POST', body: JSON.stringify(b), keepalive: true, credentials: 'omit', headers: { 'Content-Type': 'application/json' } }).catch(function () {});
    } catch (e) {}
  }
  send('pageView', { context: ctx });
  var seen = {};
  function scrolled() {
    var h = document.documentElement, room = h.scrollHeight - h.clientHeight;
    var pct = room <= 0 ? 100 : Math.round(((window.pageYOffset || h.scrollTop) / room) * 100);
    [25, 50, 75, 100].forEach(function (m) { if (pct >= m && !seen[m]) { seen[m] = 1; send('pageScroll', { scroll: m }); } });
  }
  window.addEventListener('scroll', scrolled, { passive: true });
  if ('IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (items) {
      items.forEach(function (i) {
        if (!i.isIntersecting) return;
        io.unobserve(i.target);
        send('componentImpression', { component: i.target.getAttribute('data-cms-component') });
      });
    });
    [].forEach.call(document.querySelectorAll('[data-cms-component]'), function (el) { io.observe(el); });
  }
  document.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('[data-cms-action]') : null;
    if (!a) return;
    var c = a.closest('[data-cms-component]');
    send('componentAction', { action: a.getAttribute('data-cms-action'), component: c ? c.getAttribute('data-cms-component') : '' });
  }, true);
})();

JS;

    /**
     * Validates and stores one event.
     *
     * @return int the HTTP status to answer with: 204 stored, 400 not a JSON object, 413 too large, 422 a field is wrong, 429 the day's cap is reached
     */
    public function record(string $rawBody): int
    {
        if (strlen($rawBody) > self::MAX_BODY) {
            return 413;
        }
        $in = json_decode($rawBody, true);
        if (!is_array($in) || array_is_list($in)) {
            return 400;
        }
        $row = self::validate($in);
        if ($row === null) {
            return 422;
        }
        $now = ($this->clock ?? static fn(): int => time())();
        if ($this->dailyCap > 0 && $this->today($now) >= $this->dailyCap) {
            return 429;
        }
        $this->db->prepare('INSERT INTO events (ts, name, path, component, action_id, scroll_pct, context) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([gmdate(Iso8601::UTC_FORMAT, $now), $row['name'], $row['path'], $row['component'], $row['action'], $row['scroll'], $row['context']]);
        return 204;
    }

    /** Events stored since 00:00 UTC of the day $now falls in. */
    private function today(int $now): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM events WHERE ts >= ?');
        $st->execute([gmdate('Y-m-d\T00:00:00\Z', $now)]);
        return (int) $st->fetchColumn();
    }

    /**
     * @param array<array-key, mixed> $in
     * @return array{name: string, path: string, component: string, action: string, scroll: int|null, context: string}|null
     */
    public static function validate(array $in): ?array
    {
        if (array_diff(array_keys($in), ['name', 'path', 'component', 'action', 'scroll', 'context']) !== []) {
            return null;
        }
        $name = $in['name'] ?? null;
        if (!is_string($name) || !in_array($name, self::NAMES, true)) {
            return null;
        }
        $path = is_string($in['path'] ?? null) ? Redirects::normalize($in['path']) : null;
        if ($path === null || strlen($path) > self::MAX_TEXT || preg_match('#^/[A-Za-z0-9._~%/-]*$#D', $path) !== 1) {
            return null;
        }
        $component = $in['component'] ?? '';
        $action = $in['action'] ?? '';
        foreach ([$component, $action] as $id) {
            if (!is_string($id) || ($id !== '' && preg_match(self::ID, $id) !== 1)) {
                return null;
            }
        }
        $scroll = $in['scroll'] ?? null;
        if (($name === 'pageScroll') !== ($scroll !== null) || ($scroll !== null && (!is_int($scroll) || $scroll < 0 || $scroll > 100))) {
            return null;
        }
        $ok = match ($name) {
            'componentImpression' => $component !== '' && $action === '',
            'componentAction' => $action !== '',
            default => $component === '' && $action === '',
        };
        if (!$ok) {
            return null;
        }
        $context = [];
        if (array_key_exists('context', $in)) {
            $context = self::cleanContext($in['context']);
            if ($context === null) {
                return null;
            }
        }
        return [
            'name' => $name, 'path' => $path, 'component' => $component, 'action' => $action, 'scroll' => $scroll,
            'context' => json_encode($context === [] ? new \stdClass() : $context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    /** @return array<string, mixed>|null null when anything in it is not what pageContext() produces */
    private static function cleanContext(mixed $raw): ?array
    {
        if (!is_array($raw) || (array_is_list($raw) && $raw !== [])) {
            return null;
        }
        $out = [];
        foreach ($raw as $k => $v) {
            if (in_array($k, self::SCALAR_KEYS, true) && is_string($v) && mb_strlen($v) <= self::MAX_TEXT) {
                $out[$k] = $v;
            } elseif ($k === 'word_count' && is_int($v) && $v >= 0 && $v <= 10_000_000) {
                $out[$k] = $v;
            } elseif (in_array($k, self::LIST_KEYS, true) && is_array($v) && array_is_list($v) && count($v) <= self::MAX_LIST) {
                foreach ($v as $item) {
                    if (!is_string($item) || mb_strlen($item) > 80) {
                        return null;
                    }
                }
                $out[$k] = $v;
            } else {
                return null;
            }
        }
        return $out;
    }

    /** Deletes events older than the retention window; returns how many. */
    public function prune(?int $now = null): int
    {
        $now ??= ($this->clock ?? static fn(): int => time())();
        $st = $this->db->prepare('DELETE FROM events WHERE ts < ?');
        $st->execute([gmdate(Iso8601::UTC_FORMAT, $now - self::RETENTION_DAYS * 86400)]);
        return $st->rowCount();
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $key): string
    {
        return is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';
    }
}
