<?php
declare(strict_types=1);

namespace Kip\Cms\Tests\Support;

use Kip\Http\Response;
use Kip\Testing\TestClient;

/** Small helpers shared by the admin tests. */
trait AdminHelpers
{
    private function admin(Fixture $fx, string $email = 'boss@example.test'): TestClient
    {
        $http = new TestClient($fx->app());
        $http->actingAs($fx->user($email, true));
        return $http;
    }

    /** GET the Location of a redirect, query string included. */
    private function follow(TestClient $http, Response $redirect): Response
    {
        $location = (string) $redirect->headers['Location'];
        $query = [];
        if (str_contains($location, '?')) {
            [$location, $qs] = explode('?', $location, 2);
            parse_str($qs, $query);
        }
        return $http->get($location, $query);
    }

    /** The slug-bearing file stem from an edit redirect. */
    private function stemOf(Response $redirect): string
    {
        self::assertMatchesRegularExpression('~^/admin/cms/posts/edit/([a-z0-9-]+)\?~', (string) $redirect->headers['Location']);
        preg_match('~/edit/([a-z0-9-]+)\?~', (string) $redirect->headers['Location'], $m);
        return $m[1];
    }

    /** @return array<string, string> a complete, publishable form for the editor */
    private function form(array $over = []): array
    {
        return $over + [
            'title' => 'Hello World',
            'original_title' => 'Hello World',
            'slug' => 'hello-world',
            'summary' => 'A short summary.',
            'author' => 'jane',
            'tags' => 'cms, tips',
            'body' => "First paragraph.\n",
        ];
    }

    private function cacheState(Fixture $fx, string $path): string
    {
        return (string) (new TestClient($fx->app()))->get($path)->headers['X-Kip-Cache'];
    }
}
