<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\App;
use Kip\Cms\Site\Site;
use Kip\Cms\Tests\Support\Fixture;
use PHPUnit\Framework\TestCase;

/** Site::routes() lists exactly what Site::mount() registers, so a host can test its route inventory. */
final class SiteRoutesTest extends TestCase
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

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> options, extra config */
    public static function mounts(): array
    {
        return [
            'defaults' => [[], []],
            'prefix' => [['prefix' => '/help'], []],
            'some surfaces off' => [['routes' => ['home' => false, 'search' => false, 'pages' => false, 'tag' => false]], []],
            'moved surfaces' => [['routes' => ['blog' => '/journal', 'docs' => '/manual', 'feed' => '/feed.xml']], []],
            'blog at the root' => [['routes' => ['blog' => '', 'pages' => false]], []],
            'admin off' => [['admin' => false], []],
            'sign-in off' => [['routes' => ['auth' => false]], []],
            'cross-site members' => [[], ['members_cross_site' => true]],
            'everything optional off' => [['routes' => ['home' => false, 'blog' => false, 'tag' => false, 'author' => false, 'docs' => false, 'search' => false,
                'sitemap' => false, 'feed' => false, 'robots' => false, 'members' => false, 'events' => false, 'stylesheet' => false, 'pages' => false], 'admin' => false], []],
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $extra
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mounts')]
    public function testRoutesEqualsWhatMountRegisters(array $options, array $extra): void
    {
        $config = $this->fx->config(false, $extra);
        $app = new App($config);
        Site::mount($app, $options);
        self::assertSame(self::registered($app), self::shape(Site::routes($options, $config)));
    }

    public function testRoutesReadsTheCmsKeyOfTheConfigLikeMountDoes(): void
    {
        $config = $this->fx->config(false, ['cms' => ['prefix' => '/help', 'admin' => false]]);
        $app = new App($config);
        Site::mount($app);
        $list = Site::routes([], $config);
        self::assertSame(self::registered($app), self::shape($list));
        self::assertContains('GET /help/blog', $list);
        self::assertNotContains('GET /admin/cms', $list);
    }

    public function testEntriesAreMethodThenPathInRegistrationOrder(): void
    {
        $list = Site::routes();
        self::assertContains('GET /blog/<slug>', $list);
        self::assertContains('POST /members/join', $list);
        self::assertContains('POST /admin/cms/posts/create', $list);
        self::assertContains('GET /admin/cms', $list);
        self::assertLessThan(array_search('GET /<slug>', $list, true), array_search('GET /blog', $list, true), 'the catch-all comes after the narrow routes');
        self::assertSame($list, array_values(array_unique($list)));
    }

    public function testAdminFalseLeavesNoAdminOrSignInRoute(): void
    {
        foreach (Site::routes(['admin' => false]) as $r) {
            self::assertStringNotContainsString('/admin', $r);
            self::assertStringNotContainsString('/auth/', $r);
        }
    }

    /**
     * The router keeps no parameter names, so compare shapes: <slug> and <tag> both become <>.
     *
     * @param list<string> $routes
     * @return list<string>
     */
    private static function shape(array $routes): array
    {
        return array_map(static fn(string $r): string => preg_replace('/<[a-z_]+>/', '<>', $r) ?? $r, $routes);
    }

    /** @return list<string> the app's own router table as "VERB pattern" */
    private static function registered(App $app): array
    {
        $routerProp = new \ReflectionProperty(App::class, 'router');
        $router = $routerProp->getValue($app);
        $routes = (new \ReflectionProperty($router, 'routes'))->getValue($router);
        self::assertIsArray($routes);
        $verbsIn = new \ReflectionMethod($router, 'verbsIn');
        $declarers = new \ReflectionMethod($router, 'declarers');
        $out = [];
        foreach ($routes as $route) {
            $path = $route['segments'] === [] ? '/' : '';
            foreach ($route['segments'] as [$literal, $isParam]) {
                $path .= '/' . ($isParam ? '<>' : $literal);
            }
            $verbs = $verbsIn->invoke(null, $declarers->invoke(null, new \ReflectionClass($route['class'])), $route['action']) ?: ['GET'];
            foreach ($verbs as $verb) {
                $out[] = $verb . ' ' . $path;
            }
        }
        return $out;
    }
}
