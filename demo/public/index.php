<?php
declare(strict_types=1);

$autoload = is_file(__DIR__ . '/../vendor/autoload.php') ? __DIR__ . '/../vendor/autoload.php' : __DIR__ . '/../../vendor/autoload.php';
require $autoload;

$config = require __DIR__ . '/../config.php';
$boot = require __DIR__ . '/../app/boot.php';

ob_start();
$app = $boot($config);
$app->handle(Kip\Http\Request::fromGlobals(trustedProxy: $config['trusted_proxy']))->send();
ob_end_flush();
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
$app->runDeferred();
