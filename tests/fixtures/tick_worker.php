<?php
declare(strict_types=1);

// Usage: php tick_worker.php <autoload> <config.json> <unix-time>
// Runs one Tick and prints the flipped paths as JSON.
require $argv[1];

/** @var array<string, mixed> $config */
$config = json_decode((string) file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
$now = (int) $argv[3];
echo json_encode(Kip\Cms\Tick::fromConfig($config, static fn(): int => $now)->run()->flipped);
