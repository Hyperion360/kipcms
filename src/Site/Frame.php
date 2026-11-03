<?php
declare(strict_types=1);

namespace Kip\Cms\Site;

use Kip\Cms\Analytics;
use Kip\Cms\Pagination;
use Kip\Cms\Settings;
use Kip\Http\Request;
use Kip\Http\Response;

/** Layout data shared by every public page. */
final class Frame
{
    public function __construct(private readonly Settings $settings, private readonly Request $request, private readonly Head $head, private readonly Urls $urls)
    {
    }

    /**
     * @param array<string, mixed> $extra
     * @param array<string, mixed>|null $seo a Head descriptor; omitted means a noindex head (error pages)
     * @return array<string, mixed>
     */
    public function with(string $title, array $extra = [], ?array $seo = null): array
    {
        $site = $this->settings->name();
        return $extra + [
            'title' => $title === '' ? $site : $title . ' | ' . $site,
            'title_parts' => ['page' => $title, 'site' => $site],
            'site' => $site,
            'lang' => $this->settings->language(),
            'head' => $seo === null ? $this->head->notFound() : $this->head->block($seo),
            'nav' => $this->nav(),
            'urls' => $this->urls,
            'stylesheet' => Stylesheet::href($this->urls),
            'path' => $this->request->path,
            'beacon' => $this->beacon($title === '' ? $site : $title, $extra, $seo),
        ];
    }

    /**
     * The primary navigation with the current section marked: Home is current on the home page and
     * its pages, every other item on its own address and everything beneath it.
     *
     * @return list<array{label: string, href: string, current: bool}>
     */
    private function nav(): array
    {
        $path = $this->request->path;
        $home = rtrim((string) $this->urls->home(), '/');
        $out = [];
        foreach ($this->urls->nav() as $item) {
            $href = rtrim($item['href'], '/');
            $current = $href === $home
                ? rtrim($path, '/') === $home || str_starts_with($path, $home . '/page/')
                : $path === $href || str_starts_with($path, $href . '/');
            $out[] = $item + ['current' => $current];
        }
        return $out;
    }

    /**
     * The analytics script, or '' when the site has not switched it on. Error pages and form
     * result pages (no seo descriptor, or kind "none") never carry it. It depends only on the
     * index row and the settings file, so a cached page stays identical for a given settings state.
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed>|null $seo
     */
    private function beacon(string $title, array $extra, ?array $seo): string
    {
        $events = $this->urls->events();
        if ($seo === null || ($seo['kind'] ?? 'none') === 'none' || !$this->settings->analytics() || $events === null) {
            return '';
        }
        $kind = '';
        $row = null;
        foreach (['post', 'page', 'doc'] as $key) {
            if (is_array($extra[$key] ?? null)) {
                $kind = $key === 'doc' ? 'docs' : $key;
                $row = $extra[$key];
                break;
            }
        }
        return Analytics::snippet(Analytics::pageContext($row, $this->request->path, $this->settings->baseUrl(), $title, $kind), $events);
    }

    /**
     * The old ?page=N form: a permanent redirect to the path form, or null when the query has no page.
     * A value that is not a valid page number goes to the first page.
     */
    public static function legacyPage(Request $request, string $base): ?Response
    {
        if (!array_key_exists('page', $request->get)) {
            return null;
        }
        $p = $request->get['page'];
        return Response::redirect(Pagination::url($base, is_string($p) ? (Pagination::parse($p) ?? 1) : 1), 301);
    }

    /**
     * The page a /page/N route segment names: an int to render, a redirect to the canonical
     * spelling (page one, or leading zeros), or null for a 404.
     */
    public static function routePage(string $raw, string $base): int|Response|null
    {
        $n = Pagination::parse($raw);
        if ($n === null) {
            return null;
        }
        return $n === 1 || (string) $n !== $raw ? Response::redirect(Pagination::url($base, $n), 301) : $n;
    }
}
