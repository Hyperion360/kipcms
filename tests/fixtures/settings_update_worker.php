<?php
declare(strict_types=1);

// Usage: php settings_update_worker.php <autoload> <content_dir> <key>
require $argv[1];

(new Kip\Cms\Settings($argv[2]))->update(static function (array $all) use ($argv): array {
    $all[$argv[3]] = 'worker';
    return $all;
});
echo 'done';
