<?php
declare(strict_types=1);

namespace App;

use Kip\Cms\Analytics;
use Kip\Cms\Settings;
use Kip\Http\Request;

/** Layout data shared by every public page. */
final class Frame
{
    /** @var list<array{label: string, href: string}> */
    private const NAV = [
        ['label' => 'Home', 'href' => '/'],
        ['label' => 'Blog', 'href' => '/blog'],
        ['label' => 'Docs', 'href' => '/docs'],
        ['label' => 'Search', 'href' => '/search'],
    ];

    public function __construct(private readonly Settings $settings, private readonly Request $request, private readonly Head $head)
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
            'site' => $site,
            'head' => $seo === null ? $this->head->notFound() : $this->head->block($seo),
            'nav' => self::NAV,
            'path' => $this->request->path,
            'beacon' => $this->beacon($title === '' ? $site : $title, $extra, $seo),
        ];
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
        if ($seo === null || ($seo['kind'] ?? 'none') === 'none' || !$this->settings->analytics()) {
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
        return Analytics::snippet(Analytics::pageContext($row, $this->request->path, $this->settings->baseUrl(), $title, $kind));
    }

    public static function page(Request $request): int
    {
        $p = $request->get['page'] ?? 1;
        return is_string($p) && ctype_digit($p) && (int) $p >= 1 && (int) $p <= 10_000 ? (int) $p : 1;
    }
}
