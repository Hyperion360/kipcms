<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\App;
use Kip\Cms\Site\Console;
use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

/** user:create keeps the password out of the process list and the shell history when it comes from stdin. */
final class UserCreateTest extends TestCase
{
    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function create(string $stdin, string ...$args): array
    {
        $in = fopen('php://memory', 'w+');
        fwrite($in, $stdin);
        rewind($in);
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = Console::run(['kip', 'user:create', ...$args], $this->fx->config(false), static fn(array $c): App => new App($c), __FILE__, $out, $err, $in);
        rewind($out);
        rewind($err);
        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    private function hash(string $email): string
    {
        return (string) $this->fx->pdo()->query("SELECT password_hash FROM users WHERE email = '$email'")->fetchColumn();
    }

    public function testThePasswordIsReadFromStdinWhenItIsNotAnArgument(): void
    {
        [$code, $out] = $this->create("a-long-secret\n", 'boss@example.test', '--admin');
        self::assertSame(0, $code);
        self::assertStringContainsString('Created boss@example.test', $out);
        self::assertTrue(password_verify('a-long-secret', $this->hash('boss@example.test')), 'the trailing newline is not part of the password');
        self::assertSame(1, (int) $this->fx->pdo()->query("SELECT is_admin FROM users")->fetchColumn());
    }

    public function testAShortOrMissingStdinPasswordIsRefused(): void
    {
        foreach (["short\n", "\n", ''] as $stdin) {
            [$code, , $err] = $this->create($stdin, 'boss@example.test');
            self::assertSame(2, $code, var_export($stdin, true));
            self::assertStringContainsString('at least 8 characters', $err);
        }
        self::assertSame('', $this->hash('boss@example.test'));
    }

    public function testThePasswordArgumentStillWorks(): void
    {
        self::assertSame(0, $this->create('', 'boss@example.test', 'a-long-secret')[0]);
        self::assertTrue(password_verify('a-long-secret', $this->hash('boss@example.test')));
    }

    public function testUsageNamesTheStdinForm(): void
    {
        [$code, , $err] = $this->create('');
        self::assertSame(2, $code);
        self::assertStringContainsString('user:create <email> [password]', $err);
    }
}
