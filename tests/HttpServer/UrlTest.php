<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use InvalidArgumentException;
use Larmias\Http\Message\ServerRequest;
use Larmias\Http\Message\Uri;
use Larmias\HttpServer\Message\Request;
use Larmias\HttpServer\Routing\Router;
use Larmias\HttpServer\Routing\Url;
use Larmias\Routing\Contracts\RouterFactoryInterface;
use Larmias\Routing\Contracts\RouterInterface;
use Larmias\Routing\Rule;
use LarmiasTest\HttpServer\Stub\MemoryContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionProperty;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class UrlTest extends TestCase
{
    protected MemoryContext $context;

    protected Request $request;

    protected function setUp(): void
    {
        MemoryContext::reset();
        // 每个用例重置全局配置，避免测试间相互污染
        Url::setConfig(['domain' => '', 'suffix' => '']);
        $this->context = new MemoryContext();

        $uri = (new Uri())
            ->withScheme('https')
            ->withHost('req.example.com')
            ->withPath('/current');
        $this->context->set(ServerRequestInterface::class, new ServerRequest('GET', $uri));
        $this->request = new Request($this->context);

        // Url::parseUrl() 依赖 Router::getRule()；用一个返回 null 的 mock 避免真实容器依赖
        $router = $this->createMock(RouterInterface::class);
        $router->method('getRule')->willReturn(null);
        $factory = $this->createMock(RouterFactoryInterface::class);
        $factory->method('make')->willReturn($router);
        Router::init($factory);
        // 清理同一 serverName 下之前测试遗留的 router 实例
        $ref = new ReflectionProperty(Router::class, 'routerInstances');
        $ref->setValue(null, []);
    }

    protected function tearDown(): void
    {
        Url::setConfig(['domain' => '', 'suffix' => '']);
    }

    public function testBuildRelativePath(): void
    {
        self::assertSame('https://req.example.com/user/5', $this->build('/user/{id}', ['id' => 5])->build());
    }

    public function testBuildUsesCurrentRequestHostByDefault(): void
    {
        self::assertSame('https://req.example.com/path', $this->build('/path')->build());
    }

    public function testBuildWithQueryVarsUsesRfc3986(): void
    {
        self::assertSame(
            'https://req.example.com/search?q=hello%20world',
            $this->build('/search', ['q' => 'hello world'])->build()
        );
    }

    public function testBuildMergesQueryStringFromUrl(): void
    {
        self::assertSame(
            'https://req.example.com/search?page=1&sort=name',
            $this->build('/search?page=1', ['sort' => 'name'])->build()
        );
    }

    public function testBuildWithFragment(): void
    {
        self::assertSame(
            'https://req.example.com/docs#install',
            $this->build('/docs#install')->build()
        );
    }

    public function testBuildWithExplicitDomain(): void
    {
        self::assertSame(
            'https://cdn.example.com/assets',
            $this->build('/assets')->domain('cdn.example.com')->build()
        );
    }

    public function testBuildWithDomainContainingScheme(): void
    {
        self::assertSame(
            'http://cdn.example.com/assets',
            $this->build('/assets')->domain('http://cdn.example.com')->build()
        );
    }

    public function testBuildWithAbsoluteUrlAndPort(): void
    {
        self::assertSame(
            'http://other.example.com:8080/path',
            $this->build('http://other.example.com:8080/path')->build()
        );
    }

    public function testBuildKeepsStandardPortsOutOfUrl(): void
    {
        self::assertSame(
            'http://other.example.com/path',
            $this->build('http://other.example.com:80/path')->build()
        );
    }

    public function testBuildWithExplicitSuffix(): void
    {
        self::assertSame(
            'https://req.example.com/user/list.html',
            $this->build('/user/list')->suffix('.html')->build()
        );
    }

    public function testBuildWithSuffixWithoutDot(): void
    {
        self::assertSame(
            'https://req.example.com/user/list.html',
            $this->build('/user/list')->suffix('html')->build()
        );
    }

    public function testBuildWithGlobalSuffixConfig(): void
    {
        Url::setConfig(['suffix' => '.html']);
        self::assertSame(
            'https://req.example.com/user/list.html',
            $this->build('/user/list')->build()
        );
    }

    public function testBuildWithGlobalDomainConfig(): void
    {
        Url::setConfig(['domain' => 'global.example.com']);
        self::assertSame(
            'https://global.example.com/path',
            $this->build('/path')->build()
        );
    }

    public function testBuildDoesNotAppendSuffixToPathWithExtension(): void
    {
        self::assertSame(
            'https://req.example.com/file.json',
            $this->build('/file.json')->suffix('.html')->build()
        );
    }

    public function testBuildDoesNotAppendSuffixToTrailingSlashPath(): void
    {
        self::assertSame(
            'https://req.example.com/users/',
            $this->build('/users/')->suffix('.html')->build()
        );
    }

    public function testBuildWithOptionalParameterProvided(): void
    {
        self::assertSame(
            'https://req.example.com/user/5',
            $this->build('/user[/{id}]', ['id' => 5])->build()
        );
    }

    public function testBuildWithOptionalParameterMissing(): void
    {
        self::assertSame(
            'https://req.example.com/user',
            $this->build('/user[/{id}]', [])->build()
        );
    }

    public function testBuildThrowsForMissingRequiredParameter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->build('/user/{id}', [])->build();
    }

    public function testBuildWithNamedRoute(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $rule = new Rule('GET', '/named/{id}', fn () => null);
        $router->method('getRule')->willReturn($rule);
        $factory = $this->createMock(RouterFactoryInterface::class);
        $factory->method('make')->willReturn($router);
        Router::init($factory);
        $ref = new ReflectionProperty(Router::class, 'routerInstances');
        $ref->setValue(null, []);

        self::assertSame(
            'https://req.example.com/named/9',
            $this->build('route.name', ['id' => 9])->build()
        );
    }

    public function testFluentSetters(): void
    {
        $url = $this->build();
        self::assertSame($url, $url->url('/x'));
        self::assertSame($url, $url->vars(['a' => 1]));
        self::assertSame($url, $url->suffix('.html'));
        self::assertSame($url, $url->domain('example.com'));
    }

    public function testToString(): void
    {
        self::assertSame('https://req.example.com/path', (string) $this->build('/path'));
    }

    protected function build(string $url = '', array $vars = []): Url
    {
        return new Url($this->request, $url, $vars);
    }
}
