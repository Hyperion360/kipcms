<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Admin\Routes;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class AdminAuthzTest extends TestCase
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

    private function client(?bool $admin): TestClient
    {
        $http = new TestClient($this->fx->app());
        if ($admin !== null) {
            $http->actingAs($this->fx->user($admin ? 'boss@example.test' : 'reader@example.test', $admin));
        }
        return $http;
    }

    public function testAnonymousGetsA404OnEveryAdminScreen(): void
    {
        $site404 = $this->client(null)->get('/no-such-page/at-all')->body;
        self::assertStringContainsString('Not Found', $site404);
        foreach (Routes::GET as $path) {
            $r = $this->client(null)->get($path);
            self::assertSame(404, $r->status, $path);
            self::assertSame($site404, $r->body, $path);
        }
    }

    /** PATCH and OPTIONS cannot be claimed: the router only knows GET, POST, PUT and DELETE (see docs/security.md). */
    public function testAnonymousGetsTheSame404ForEveryVerbOnEveryAdminPath(): void
    {
        $unknown = $this->client(null)->request('GET', '/admin/cms/posts');
        self::assertSame(404, $unknown->status);
        foreach (array_merge(Routes::GET, Routes::POST) as $path) {
            foreach (['PUT', 'DELETE'] as $verb) {
                $r = $this->client(null)->request($verb, $path);
                self::assertSame(404, $r->status, "$verb $path");
                self::assertSame($unknown->body, $r->body, "$verb $path");
                self::assertArrayNotHasKey('Allow', $r->headers, "$verb $path");
            }
        }
    }

    /** A stranger must not tell a real admin address from an unknown one by status, body or headers, on any routed verb. */
    public function testRealAndUnknownAdminAddressesAreIdenticalToAStranger(): void
    {
        $real = ['/admin/cms', '/admin/cms/posts', '/admin/cms/posts/edit/2026-10-27-alpha', '/admin/cms/settings/save', '/admin/cms/content/edit/pages/about'];
        $unknown = ['/admin', '/admin/nope', '/admin/cms/nope', '/admin/cms/a/b/c', '/admin/cms/a/b/c/d/e', '/admin/cms/posts/edit/x/y', '/admin/cms/posts/save'];
        $seen = static function (\Kip\Http\Response $r): array {
            $h = $r->headers;
            unset($h['X-Kip-Cache']);
            ksort($h);
            return [$r->status, $r->body, $h];
        };
        foreach (['GET', 'POST', 'PUT', 'DELETE', 'HEAD'] as $verb) {
            $want = $seen($this->client(null)->request($verb, '/admin/cms/posts'));
            self::assertSame(404, $want[0], $verb);
            self::assertArrayNotHasKey('Allow', $want[2], $verb);
            foreach (array_merge($real, $unknown) as $path) {
                self::assertSame($want, $seen($this->client(null)->request($verb, $path)), "$verb $path");
            }
        }
    }

    public function testAnonymousHeadOnAnAdminScreenIsTheSame404(): void
    {
        foreach (Routes::GET as $path) {
            $r = $this->client(null)->request('HEAD', $path);
            self::assertSame(404, $r->status, $path);
            self::assertArrayNotHasKey('Allow', $r->headers, $path);
        }
    }

    /**
     * The one remaining difference, pinned so docs/security.md stays true. The admin cannot use #[Auth]
     * (which would make guest_verb_mismatch_as_404 apply) because #[Auth] answers a guest on the right verb
     * with a redirect to the login page, which would replace the 404 every stranger gets today. So PATCH
     * and OPTIONS, which no route attribute declares, still get the router's 405 on a real admin address.
     */
    public function testPatchAndOptionsStillGetTheRouters405OnARealAdminAddress(): void
    {
        foreach (['PATCH', 'OPTIONS'] as $verb) {
            $real = $this->client(null)->request($verb, '/admin/cms/posts');
            self::assertSame(405, $real->status, $verb);
            self::assertArrayHasKey('Allow', $real->headers, $verb);
            self::assertSame(404, $this->client(null)->request($verb, '/nothing-here.html')->status, $verb);
        }
    }

    public function testAnAdminGetsA405ForAWrongVerbOnARealScreen(): void
    {
        $r = $this->client(true)->request('DELETE', '/admin/cms/posts');
        self::assertSame(405, $r->status);
    }

    public function testAnonymousGetsA404EvenWithAForgedUserIdInASessionWithoutAnEpoch(): void
    {
        $http = new TestClient($this->fx->app());
        $http->session->set('user_id', 1);
        self::assertSame(404, $http->get('/admin/cms')->status);
    }

    public function testALoggedInNonAdminIsRedirectedToLoginOnEveryScreen(): void
    {
        $http = $this->client(false);
        foreach (Routes::GET as $path) {
            $r = $http->get($path);
            self::assertSame(302, $r->status, $path);
            self::assertSame('/auth/login', $r->headers['Location'], $path);
        }
    }

    public function testAnAdminSeesTheDashboard(): void
    {
        $r = $this->client(true)->get('/admin/cms');
        self::assertSame(200, $r->status);
        self::assertStringContainsString('Dashboard', $r->body);
        self::assertStringContainsString('boss@example.test', $r->body);
    }

    public function testAnAdminWhoIsDemotedLosesAccessOnTheNextRequest(): void
    {
        $http = new TestClient($this->fx->app());
        $id = $this->fx->user('boss@example.test', true);
        $http->actingAs($id);
        self::assertSame(200, $http->get('/admin/cms')->status);
        $this->fx->pdo()->exec("UPDATE users SET is_admin = 0 WHERE id = $id");
        self::assertSame(302, $http->get('/admin/cms')->status);
    }

    public function testARevokedSessionAfterPasswordChangeIs404(): void
    {
        $http = new TestClient($this->fx->app());
        $id = $this->fx->user('boss@example.test', true);
        $http->actingAs($id);
        $this->fx->pdo()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash('changed', PASSWORD_DEFAULT), $id]);
        self::assertSame(404, $http->get('/admin/cms')->status);
    }

    public function testAdminPagesAreNeverServedFromThePageCache(): void
    {
        $http = $this->client(true);
        $http->get('/admin/cms');
        $r = $http->get('/admin/cms');
        self::assertNotSame('HIT', $r->headers['X-Kip-Cache'] ?? '');
    }

    public function testLoginRoundTripReachesTheDashboard(): void
    {
        $this->fx->user('boss@example.test', true, 'correct horse');
        $http = new TestClient($this->fx->app());
        self::assertSame(200, $http->get('/auth/login')->status);
        $bad = $http->post('/auth/attempt', ['email' => 'boss@example.test', 'password' => 'nope']);
        self::assertSame(200, $bad->status);
        self::assertStringContainsString('Wrong email or password', $bad->body);
        $ok = $http->post('/auth/attempt', ['email' => 'boss@example.test', 'password' => 'correct horse']);
        self::assertSame(302, $ok->status);
        self::assertSame('/admin/cms', $ok->headers['Location']);
        self::assertSame(200, $http->get('/admin/cms')->status);
    }
}
