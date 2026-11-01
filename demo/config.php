<?php
declare(strict_types=1);

// KIP_DATA_DIR holds the SQLite files, KIP_CONTENT_DIR the markdown tree.
// Unset, both live beside this file.
$dataDir = getenv('KIP_DATA_DIR') ?: __DIR__ . '/data';
$contentDir = getenv('KIP_CONTENT_DIR') ?: __DIR__ . '/content';

return [
    'env' => getenv('KIP_ENV') ?: 'prod',
    'db' => ['dsn' => 'sqlite:' . $dataDir . '/cms.sqlite'],
    'cache_db' => ['dsn' => 'sqlite:' . $dataDir . '/cache.sqlite', 'ttl_seconds' => 86400, 'max_pages' => 2000],
    'content_dir' => $contentDir,
    'data_dir' => $dataDir,
    // The directory that URL path /media/ maps to. Uploads land in media/YYYY/MM/ inside it.
    'media_dir' => getenv('KIP_MEDIA_DIR') ?: __DIR__ . '/public/media',
    // Counted per address before routing. Keyed by the first URL segment: the members form (/members/join)
    // and the analytics intake (/cms/events; one page view can send a handful of events, so the cap is generous).
    'rate_limit' => ['members' => ['max' => 10, 'window' => 3600], 'cms' => ['max' => 600, 'window' => 3600]],
    // Global caps on NEW guest rows per UTC day, across all visitors (0 turns one off). The per-address
    // rate limit above cannot stop many addresses; these bound how large the tables can grow in a day.
    'caps' => ['members_per_day' => 2000, 'events_per_day' => 50000],
    // Set true only if a static copy of the site on another domain posts its members form here. It adds one
    // route, /members/join-from-static, that skips the same-origin check (see docs/security.md).
    'members_cross_site' => false,
    // Search Console import (php bin/kip cms:gsc:fetch). Both are unset until the owner creates a free
    // service account; the command then fails loudly and says what is missing.
    'gsc' => ['credentials_file' => getenv('KIP_GSC_CREDENTIALS') ?: '', 'site_url' => getenv('KIP_GSC_SITE') ?: ''],
    'app_dir' => __DIR__ . '/app',
    'views' => __DIR__ . '/app/views',
    'controller_namespace' => 'App\\Controllers\\',
    'trusted_proxy' => (bool) getenv('KIP_TRUSTED_PROXY'),
    'session_cookie_samesite' => 'Lax',
];
