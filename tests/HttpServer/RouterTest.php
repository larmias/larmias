<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use Larmias\Di\Container;
use Larmias\HttpServer\Routing\Router;
use Larmias\Routing\Contracts\RouterFactoryInterface;
use Larmias\Routing\Contracts\RouterInterface;
use Larmias\Routing\Router as BaseRouter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class RouterTest extends TestCase
{
    /** @var array<string, RouterInterface> */
    private array $routerInstances = [];

    protected function setUp(): void
    {
        $container = Container::getInstance();
        $factory = new class($container) implements RouterFactoryInterface {
            public function __construct(private Container $container)
            {
            }

            public function make(): RouterInterface
            {
                return $this->container->make(BaseRouter::class, [], true);
            }
        };
        Router::init($factory);

        $ref = new ReflectionProperty(Router::class, 'routerInstances');
        $this->routerInstances = $ref->getValue();
        $ref->setValue(null, []);
    }

    protected function tearDown(): void
    {
        $ref = new ReflectionProperty(Router::class, 'routerInstances');
        $ref->setValue(null, $this->routerInstances);

        $serverName = new ReflectionProperty(Router::class, 'serverName');
        $serverName->setValue(null, 'http');
    }

    public function testHttpVerbHelpers(): void
    {
        Router::get('/get', 'get-handler');
        Router::post('/post', 'post-handler');
        Router::put('/put', 'put-handler');
        Router::delete('/delete', 'delete-handler');
        Router::patch('/patch', 'patch-handler');
        Router::head('/head', 'head-handler');

        $rules = Router::getRules();
        self::assertCount(6, $rules);

        $methods = array_map(fn ($rule) => $rule->getMethod(), $rules);
        self::assertSame(['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD'], $methods);
    }

    public function testGetRouterReturnsSameInstance(): void
    {
        self::assertSame(Router::getRouter(), Router::getRouter());
        self::assertNotSame(Router::getRouter('http'), Router::getRouter('ws'));
    }

    public function testAddServerRoutesToSeparateRouter(): void
    {
        Router::addServer('ws', function () {
            Router::get('/ws', 'ws-handler');
        });

        self::assertCount(1, Router::getRouter('ws')->getRules());
        self::assertCount(0, Router::getRouter('http')->getRules());

        // addServer 结束后应恢复默认 serverName
        Router::get('/http', 'http-handler');
        self::assertCount(1, Router::getRouter('http')->getRules());
    }

    public function testAddServerRestoresDefaultServerAfterException(): void
    {
        try {
            Router::addServer('ws', function () {
                throw new \RuntimeException('failed');
            });
        } catch (\RuntimeException) {
        }

        Router::get('/http', 'http-handler');

        self::assertCount(1, Router::getRouter('http')->getRules());
        self::assertCount(0, Router::getRouter('ws')->getRules());
    }

    public function testStaticCallIsForwarded(): void
    {
        Router::get('/x', 'handler')->name('named.route');
        self::assertNotNull(Router::getRule('named.route'));
    }

    public function testMethodNotAllowedDispatchIncludesAllowedMethods(): void
    {
        Router::get('/allowed', 'handler');
        Router::head('/allowed', 'head-handler');

        $dispatched = Router::dispatch('POST', '/allowed');

        self::assertSame(2, $dispatched->status);
        self::assertSame(['GET', 'HEAD'], $dispatched->allowedMethods);
    }
}
