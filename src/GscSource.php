<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Where one day of Search Console numbers comes from. The real one talks to Google (GscApiSource);
 * tests hand in fixtures, so nothing in the suite can reach a network.
 */
interface GscSource
{
    /**
     * @return array{pages: list<array{url: string, clicks: int, impressions: int, ctr: float, position: float}>, queries: list<array{query: string, clicks: int, impressions: int, position: float}>}
     * @throws GscException on any credential, network or API failure
     */
    public function day(string $date): array;
}
