<?php
declare(strict_types=1);

$autoload = is_file(__DIR__ . '/../vendor/autoload.php') ? __DIR__ . '/../vendor/autoload.php' : __DIR__ . '/../../vendor/autoload.php';
require $autoload;

$config = require __DIR__ . '/../config.php';
$boot = require __DIR__ . '/../app/boot.php';

ob_start();
$request = Kip\Http\Request::fromGlobals(trustedProxy: $config['trusted_proxy']);
// A real session, started on first use: without it the login would be forgotten before the next page.
$app = $boot($config, Kip\Cms\Site\Sessions::lazy($config, $request->secure));
// Lazy tick BEFORE handle(): a warm page cache answers inside handle() without
// running a controller, so ticking from a controller would skip cached pages.
// At most one scan per minute; a failure must never take the site down.
try {
    foreach (Kip\Cms\Tick::fromConfig($config)->lazy()->errors as $path => $why) {
        error_log("kip tick skipped $path: $why");
    }
} catch (Throwable $e) {
    error_log('kip tick failed: ' . $e->getMessage());
}
$app->handle($request)->send();
ob_end_flush();
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
$app->runDeferred();
