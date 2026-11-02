<?php
declare(strict_types=1);

use Kip\App;
use Kip\Cms\Site\Site;
use Kip\Session;

/**
 * Builds the app from a config array. Shared by public/index.php, bin/kip and
 * the tests, so all three see the same routes. The site itself lives in the
 * package (Kip\Cms\Site); this file only hands it the config.
 *
 * @param array<string, mixed> $config
 */
return static function (array $config, ?Session $session = null): App {
    $app = new App($config, $session);
    Site::mount($app);
    return $app;
};
