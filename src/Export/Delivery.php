<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

/** How each class of file is served: its content type and its cache-control, decided by path alone. */
final class Delivery
{
    public const SHORT = 'public, max-age=300';
    public const IMMUTABLE = 'public, max-age=31536000, immutable';
    public const ASSET = 'public, max-age=86400';

    private const TYPES = [
        'html' => 'text/html; charset=utf-8',
        'xml' => 'application/xml; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'pdf' => 'application/pdf',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mp3' => 'audio/mpeg',
        'zip' => 'application/zip',
        'map' => 'application/json; charset=utf-8',
    ];

    private const GENERATED = ['sitemap.xml', 'rss.xml', 'robots.txt', 'search-index.json', '_redirects', '_headers'];

    public static function contentType(string $target): string
    {
        $base = basename($target);
        if ($base === '_redirects' || $base === '_headers') {
            return 'text/plain; charset=utf-8';
        }
        return self::TYPES[strtolower(pathinfo($base, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /** A fingerprinted asset: a hex run of eight or more characters before the extension, as in app.3f9a1c2b.css. */
    public static function isHashed(string $target): bool
    {
        return preg_match('/[.-][0-9a-f]{8,}\.[A-Za-z0-9]+$/D', $target) === 1;
    }

    public static function cacheControl(string $target): string
    {
        if (str_ends_with($target, '.html') || in_array($target, self::GENERATED, true)) {
            return self::SHORT;
        }
        return self::isHashed($target) ? self::IMMUTABLE : self::ASSET;
    }
}
