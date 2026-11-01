<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Tests\Support\AdminHelpers;
use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

/** Plan 3.16: every successful write response tells an external CDN or proxy to purge. */
final class CacheInvalidateHeaderTest extends TestCase
{
    use AdminHelpers;

    private const HEADER = 'X-Kip-Cache-Invalidate';

    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
        $this->fx->reindex();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    public function testSuccessfulWritesCarryTheHeader(): void
    {
        $admin = $this->admin($this->fx);
        $created = $admin->postWithToken('/admin/cms/posts/create', $this->form(['title' => 'Header Probe', 'slug' => 'header-probe']));
        self::assertSame(302, $created->status);
        self::assertSame('/*', $created->headers[self::HEADER] ?? null);
        $saved = $admin->postWithToken('/admin/cms/authors/create', ['id' => 'probe', 'name' => 'Probe', 'bio' => 'x', 'url' => '']);
        self::assertSame(302, $saved->status);
        self::assertSame('/*', $saved->headers[self::HEADER] ?? null);
    }

    public function testReadsAndRefusedWritesDoNot(): void
    {
        $admin = $this->admin($this->fx);
        self::assertArrayNotHasKey(self::HEADER, $admin->get('/admin/cms/posts')->headers);
        self::assertArrayNotHasKey(self::HEADER, $admin->get('/')->headers);
        $refused = $admin->postWithToken('/admin/cms/posts/create', $this->form(['title' => '']));
        self::assertGreaterThanOrEqual(400, $refused->status);
        self::assertArrayNotHasKey(self::HEADER, $refused->headers);
        $deleted = $admin->postWithToken('/admin/cms/authors/delete/danilo', []);
        self::assertStringContainsString('refused=1', (string) $deleted->headers['Location']);
        self::assertArrayNotHasKey(self::HEADER, $deleted->headers);
    }

    public function testAnonymousAndTokenlessPostsDoNot(): void
    {
        $admin = $this->admin($this->fx);
        $admin->csrfToken();
        $r = $admin->post('/admin/cms/posts/create', ['title' => 'x']);
        self::assertSame(403, $r->status);
        self::assertArrayNotHasKey(self::HEADER, $r->headers);
    }
}
