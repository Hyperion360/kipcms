<?php
declare(strict_types=1);

namespace Kip\Cms\Site;

use Kip\App;

/**
 * The `vendor/bin/kipcms` command: KipCMS's own commands for an app that does not write its own bin
 * script. It finds the app config (`--config=PATH`, then the KIP_CONFIG variable, then `config.php` in
 * the working directory), builds a plain App from it, and mounts the site with the options under the
 * config's `cms` key. An app that needs more (a layout hook, an admin check) keeps its own bin script
 * and calls Console::run itself.
 */
final class Cli
{
    /**
     * @param list<string> $argv the full argument vector
     * @param string $cwd the directory relative config paths are read from
     * @param string $script the path of the bin script, which schedule:run hands to the scheduler
     * @param string|null $envConfig the value of KIP_CONFIG, if set
     * @param resource|null $out
     * @param resource|null $err
     * @param resource|null $in
     */
    public static function run(array $argv, string $cwd, string $script, ?string $envConfig = null, $out = null, $err = null, $in = null): int
    {
        $path = $envConfig !== null && $envConfig !== '' ? $envConfig : null;
        $args = [];
        foreach ($argv as $i => $arg) {
            if ($i > 0 && str_starts_with($arg, '--config=')) {
                $path = substr($arg, 9);
                continue;
            }
            $args[] = $arg;
        }
        $file = self::absolute($path ?? 'config.php', $cwd);
        $stderr = $err ?? STDERR;
        if (!is_file($file)) {
            fwrite($stderr, "No config file at $file. Pass --config=PATH or set KIP_CONFIG, or run from the folder that holds config.php.\n");
            return 2;
        }
        $config = (static fn(): mixed => require $file)();
        if (!is_array($config)) {
            fwrite($stderr, "The config file $file must return an array.\n");
            return 2;
        }
        $boot = static function (array $c): App {
            $app = new App($c);
            Site::mount($app);
            return $app;
        };
        return Console::run($args, $config, $boot, $script, $out, $stderr, $in, $file);
    }

    private static function absolute(string $path, string $cwd): string
    {
        return str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1 ? $path : rtrim($cwd, '/') . '/' . $path;
    }
}
