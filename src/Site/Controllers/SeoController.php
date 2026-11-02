<?php
declare(strict_types=1);

namespace Kip\Cms\Site\Controllers;

use Kip\Cms\Feed;
use Kip\Cms\Query;
use Kip\Cms\Robots;
use Kip\Cms\Settings;
use Kip\Cms\Site\Urls;
use Kip\Cms\Sitemap;
use Kip\Http\Response;

/**
 * sitemap.xml, rss.xml and robots.txt. These are ordinary cacheable GETs: the
 * queries go through Kip\Database, so the page cache tags each response with
 * the content tables and any index write purges it. Absolute URLs come from
 * base_url in settings.json; without it the sitemap and feed answer 404 rather
 * than guess a host from the request.
 */
final class SeoController
{
    public function __construct(private readonly Query $query, private readonly Settings $settings, private readonly Urls $urls)
    {
    }

    public function sitemap(): Response
    {
        $base = $this->settings->baseUrl();
        if ($base === '') {
            return $this->unconfigured();
        }
        return new Response(Sitemap::xml($this->query->sitemapRows(), $base, $this->settings->timezone(), $this->urls), 200, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    public function rss(): Response
    {
        $base = $this->settings->baseUrl();
        if ($base === '') {
            return $this->unconfigured();
        }
        $xml = Feed::rss($this->query->rssPosts(), $base, $this->settings->name(), $this->settings->description(), $this->settings->timezone(), $this->urls);
        return new Response($xml, 200, ['Content-Type' => 'application/rss+xml; charset=utf-8']);
    }

    public function robots(): Response
    {
        return new Response(Robots::txt($this->settings->baseUrl(), $this->urls), 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function unconfigured(): Response
    {
        return new Response("Set base_url (in the app config under cms, or in content/settings.json) to enable this file.\n", 404, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
