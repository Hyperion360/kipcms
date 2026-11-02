<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

/**
 * The login has to survive to the next request in a real PHP server, where every request is a
 * fresh process. TestClient shares one in-memory session across calls, so it cannot catch a
 * session that is never stored: this runs the demo over `php -S` and follows the cookie.
 */
final class DemoLoginTest extends TestCase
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
        $this->fx->seed();
        $this->fx->reindex();
        $this->fx->user('boss@example.test', true, 'a-long-secret');
        $env = [
            'KIP_DATA_DIR' => $this->fx->data,
            'KIP_CONTENT_DIR' => $this->fx->content,
            'KIP_MEDIA_DIR' => $this->fx->media,
            'PATH' => (string) getenv('PATH'),
        ];
        $root = dirname(__DIR__) . '/demo/public';
        $this->server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, '-t', $root, $root . '/index.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env,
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

    /**
     * @param array<string, string> $form
     * @return array{0: int, 1: string, 2: list<string>} status, body, response headers
     */
    private function http(string $method, string $path, array $form = [], string $cookie = ''): array
    {
        $headers = "Host: 127.0.0.1:" . self::PORT . "\r\n";
        if ($cookie !== '') {
            $headers .= "Cookie: $cookie\r\n";
        }
        $opts = ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10];
        if ($form !== []) {
            $headers .= "Content-Type: application/x-www-form-urlencoded\r\nOrigin: http://127.0.0.1:" . self::PORT . "\r\n";
            $opts['content'] = http_build_query($form);
        }
        $opts['header'] = $headers;
        $body = (string) file_get_contents('http://127.0.0.1:' . self::PORT . $path, false, stream_context_create(['http' => $opts]));
        /** @var list<string> $rh */
        $rh = $http_response_header ?? [];
        preg_match('#\s(\d{3})\s#', $rh[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), $body, $rh];
    }

    /** @param list<string> $headers */
    private function cookie(array $headers): string
    {
        foreach ($headers as $h) {
            if (stripos($h, 'Set-Cookie:') === 0) {
                return trim(explode(';', substr($h, 11))[0]);
            }
        }
        return '';
    }

    public function testLoginPersistsToTheNextRequest(): void
    {
        [, $page, $h] = $this->http('GET', '/auth/login');
        $cookie = $this->cookie($h);
        self::assertStringContainsString('<form', $page);

        [$status, , $h2] = $this->http('POST', '/auth/attempt', ['email' => 'boss@example.test', 'password' => 'a-long-secret', '_token' => ''], $cookie);
        self::assertSame(302, $status, 'a correct password redirects');
        $cookie = $this->cookie($h2) ?: $cookie;
        self::assertNotSame('', $cookie, 'the login sets a session cookie');

        [$admin, $body] = $this->http('GET', '/admin/cms', [], $cookie);
        self::assertSame(200, $admin, 'the admin dashboard loads on the request after login');
        self::assertStringContainsString('boss@example.test', $body);

        [$again] = $this->http('GET', '/admin/cms/settings', [], $cookie);
        self::assertSame(200, $again, 'and the one after that');

        [$stranger] = $this->http('GET', '/admin/cms');
        self::assertSame(404, $stranger, 'without the cookie the admin does not exist');
    }
}
