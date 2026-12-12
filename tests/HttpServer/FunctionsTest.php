<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ContextInterface;
use Larmias\Di\Container;
use Larmias\Http\Message\ServerRequest;
use Larmias\Http\Message\Uri;
use Larmias\HttpServer\Contracts\RequestInterface;
use Larmias\HttpServer\Message\Request;
use Larmias\HttpServer\Routing\Router;
use Larmias\HttpServer\Routing\Url;
use Larmias\Routing\Contracts\RouterFactoryInterface;
use Larmias\Routing\Contracts\RouterInterface;
use LarmiasTest\HttpServer\Stub\MemoryContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionProperty;

use function Larmias\HttpServer\url;
use function Larmias\HttpServer\url_string;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FunctionsTest extends TestCase
{
    private Container $container;

    private ?Container $previousContainer = null;

    protected function setUp(): void
    {
        Url::setConfig(['domain' => '', 'suffix' => '']);
        MemoryContext::reset();
        $context = new MemoryContext();

        $uri = (new Uri())->withScheme('http')->withHost('example.com')->withPath('/');
        $context->set(ServerRequestInterface::class, new ServerRequest('GET', $uri));

        $this->container = new Container();
        $this->container->bind(ContextInterface::class, $context);
        $this->container->bind(RequestInterface::class, Request::class);
        $this->previousContainer = ApplicationContext::hasContainer() ? ApplicationContext::getContainer() : null;
        ApplicationContext::setContainer($this->container);

        // Url::parseUrl() 依赖 Router::getRule()
        $router = $this->createMock(RouterInterface::class);
        $router->method('getRule')->willReturn(null);
        $factory = $this->createMock(RouterFactoryInterface::class);
        $factory->method('make')->willReturn($router);
        Router::init($factory);
        $ref = new ReflectionProperty(Router::class, 'routerInstances');
        $ref->setValue(null, []);
    }

    protected function tearDown(): void
    {
        Url::setConfig(['domain' => '', 'suffix' => '']);
        if ($this->previousContainer !== null) {
            ApplicationContext::setContainer($this->previousContainer);
        }
    }

    public function testUrlHelperBuildsUrlObject(): void
    {
        $url = url('/hello', ['name' => 'larmias']);
        self::assertInstanceOf(Url::class, $url);
        self::assertSame('http://example.com/hello?name=larmias', $url->build());
    }

    public function testUrlStringHelperReturnsString(): void
    {
        self::assertSame('http://example.com/hello', url_string('/hello'));
    }
}
