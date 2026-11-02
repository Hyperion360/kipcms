<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\App;
use Kip\Cms\Site\Sessions;
use Kip\Cms\Site\Site;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Session;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** The admin gate working inside a host app that has its own session and its own users. */
final class HostSessionTest extends TestCase
{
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

    /** A host that keeps its signed-in person under its own session key, no CMS users row at all. */
    private function host(): TestClient
    {
        $app = new App($this->fx->config(false));
        Site::mount($app, ['admin' => static fn(Session $s): ?string => $s->get('host_admin_email')]);
        return new TestClient($app);
    }

    public function testAHostAdminReachesTheAdminWithoutACmsUser(): void
    {
        $http = $this->host();
        $http->session->set('host_admin_email', 'owner@host.test');
        $res = $http->get('/admin/cms');
        self::assertSame(200, $res->status);
        self::assertStringContainsString('owner@host.test', $res->body);
        self::assertSame(200, $http->get('/admin/cms/settings')->status);
        $saved = $http->postWithToken('/admin/cms/settings/save', ['name' => 'Renamed', 'description' => '', 'base_url' => 'https://example.test', 'org_type' => 'Organization', 'org_name' => '', 'timezone' => 'UTC', 'logo' => '', 'same_as' => '']);
        self::assertSame(302, $saved->status, 'a write passes the CSRF check on the host session');
    }

    public function testAVisitorTheHostDoesNotNameGetsTheSite404(): void
    {
        foreach (['/admin/cms', '/admin/cms/settings'] as $path) {
            self::assertSame(404, $this->host()->get($path)->status, $path);
        }
        self::assertSame(404, $this->host()->post('/admin/cms/settings/save', ['name' => 'x'])->status);
    }

    public function testCmsUsersAreIgnoredWhileTheHostOwnsTheCheck(): void
    {
        $http = $this->host();
        $http->actingAs($this->fx->user('cmsadmin@example.test', true));
        self::assertSame(404, $http->get('/admin/cms')->status, 'a CMS login does not count when the host decides');
    }

    public function testTheSessionCookieNameIsConfigurableAndChecked(): void
    {
        self::assertInstanceOf(Session::class, Sessions::lazy(['cms' => ['session_name' => 'myapp_sid']]));
        foreach (['', 'has space', '9start', str_repeat('a', 65), 5] as $bad) {
            try {
                Sessions::lazy(['cms' => ['session_name' => $bad]]);
                self::fail('accepted ' . var_export($bad, true));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        session_name('PHPSESSID');
    }

    public function testANonCallableAdminOptionIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Site::mount(new App($this->fx->config(false)), ['admin' => 'not-a-function']);
    }
}
