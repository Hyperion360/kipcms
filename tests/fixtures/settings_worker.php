<?php
declare(strict_types=1);

// Usage: php settings_worker.php <autoload> <content_dir>
require $argv[1];

(new Kip\Cms\Settings($argv[2]))->write(['name' => 'From worker']);
echo 'done';
