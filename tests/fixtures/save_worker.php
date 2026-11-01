<?php
declare(strict_types=1);

// Usage: php save_worker.php <autoload> <target> <variant> <rounds>
require $argv[1];

use Kip\Cms\Document;

[, , $target, $variant, $rounds] = $argv;
$body = str_repeat("variant $variant line\n", 4000);
$doc = new Document(['title' => "Variant $variant", 'slug' => 'v-' . $variant], $body);
for ($i = 0; $i < (int) $rounds; $i++) {
    $doc->save($target);
}
