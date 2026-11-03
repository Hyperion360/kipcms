<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

/**
 * Follows docs/integration.md literally: the "Mount It" front controller is copied out of the doc
 * into a throwaway app that has nothing from the demo, and served with `php -S`. If the doc drifts
 * from what works, this fails.
 */
final class ThrowawayAppTest extends TestCase
{
    private const PORT = 8097;
    private Fixture $fx;
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is disabled');
        }
        $this->fx = new Fixture();
        $this->fx->write('authors/danilo.md', "---\nname: Danilo\n---\nAbout.\n");
        $this->fx->write('posts/2026-10-27-alpha.md', $this->fx->post('Alpha', '2026-10-27T09:00:00Z'));

        $doc = (string) file_get_contents(dirname(__DIR__) . '/docs/integration.md');
        $section = substr($doc, (int) strpos($doc, "## Mount It"));
        self::assertSame(1, preg_match('/```php\n(.*?)```/s', $section, $m), 'the doc has a php block under "Mount It"');

        $app = $this->fx->root . '/app';
        mkdir($app . '/public', 0775, true);
        mkdir($app . '/vendor', 0775, true);
        file_put_contents($app . '/vendor/autoload.php', "<?php\nrequire " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\n");
        file_put_contents($app . '/public/index.php', $m[1]);
        $config = $this->fx->config();
        unset($config['media_mover'], $config['app_dir']);
        // A fresh checkout: nothing under var/ exists yet, so the front controller must create it.
        $config['data_dir'] = $app . '/var/data';
        $config['db'] = ['dsn' => 'sqlite:' . $app . '/var/data/cms.sqlite'];
        $config['cache_db'] = ['dsn' => 'sqlite:' . $app . '/var/data/cache.sqlite', 'ttl_seconds' => 86400, 'max_pages' => 500];
        $config['media_dir'] = $app . '/var/data/media';
        $config['cms'] = ['base_url' => 'https://example.test'];
        file_put_contents($app . '/config.php', '<?php return ' . var_export($config, true) . ';');

        $this->server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, '-t', $app . '/public', $app . '/public/index.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        for ($i = 0; $i < 50; $i++) {
            $sock = @fsockopen('127.0.0.1', self::PORT, $errno, $errstr, 0.1);
            if ($sock !== false) {
                fclose($sock);
                return;
            }
            usleep(100_000);
        }
        self::fail('the php -S server did not come up on port ' . self::PORT);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->fx->cleanup();
    }

    /** @return array{0: int, 1: string} */
    private function get(string $path): array
    {
        $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10]]);
        $body = (string) file_get_contents('http://127.0.0.1:' . self::PORT . $path, false, $ctx);
        /** @var list<string> $rh */
        $rh = $http_response_header ?? [];
        preg_match('#\s(\d{3})\s#', $rh[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), $body];
    }

    public function testTheDocumentedFrontControllerServesTheSite(): void
    {
        // First request on a fresh checkout: no data folder, no index yet. It must serve, not die.
        self::assertSame(200, $this->get('/auth/login')[0]);
        self::assertDirectoryExists($this->fx->root . '/app/var/data', 'the front controller created the data directory');
        self::assertSame(404, $this->get('/blog/alpha')[0], 'nothing is indexed yet');

        $config = require $this->fx->root . '/app/config.php';
        $out = fopen('php://memory', 'w+');
        self::assertSame(0, \Kip\Cms\Site\Console::run(['kipcms', 'cms:reindex'], $config, static fn(array $c): \Kip\App => throw new \LogicException('no boot'), __FILE__, $out, $out));

        [$status, $body] = $this->get('/blog/alpha');
        self::assertSame(200, $status);
        self::assertStringContainsString('Alpha', $body);
        self::assertSame(200, $this->get('/sitemap.xml')[0]);
        self::assertSame(404, $this->get('/admin/cms')[0], 'the admin looks like a missing page to a visitor');
    }
}
