<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use BadMethodCallException;
use Larmias\Http\Message\ServerRequest;
use Larmias\Http\Message\Uri;
use Larmias\HttpServer\Message\Request;
use Larmias\Routing\Dispatched;
use LarmiasTest\HttpServer\Stub\MemoryContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class RequestTest extends TestCase
{
    protected MemoryContext $context;

    protected function setUp(): void
    {
        MemoryContext::reset();
        $this->context = new MemoryContext();
    }

    public function testQueryAndPost(): void
    {
        $req = $this->makeRequest(queryParams: ['name' => 'larmias', 'nested' => ['id' => 7]]);
        self::assertSame('larmias', $req->query('name'));
        self::assertSame(7, $req->query('nested.id'));
        self::assertSame('default', $req->query('missing', 'default'));
        self::assertSame(['name' => 'larmias', 'nested' => ['id' => 7]], $req->query());
    }

    public function testPostFromParsedBody(): void
    {
        $req = $this->makeRequest(method: 'POST', parsedBody: ['title' => 'hello']);
        self::assertSame('hello', $req->post('title'));
        self::assertSame(['title' => 'hello'], $req->post());
    }

    public function testInputMergesRouteQueryAndBody(): void
    {
        $dispatched = new Dispatched(1, null, ['id' => 5]);
        $req = $this->makeRequest(
            queryParams: ['q' => 'search'],
            parsedBody: ['name' => 'body'],
            attributes: [Dispatched::class => $dispatched]
        );
        self::assertSame(5, $req->input('id'));
        self::assertSame('search', $req->input('q'));
        self::assertSame('body', $req->input('name'));
        self::assertSame(['id', 'q', 'name'], array_keys($req->all()));
    }

    public function testInputsReturnsDefaultsForMissingKeys(): void
    {
        $req = $this->makeRequest(queryParams: ['a' => 1]);
        self::assertSame(['a' => 1, 'b' => null], $req->inputs(['a', 'b']));
        self::assertSame(['a' => 1, 'b' => 'default'], $req->inputs(['a', 'b'], ['b' => 'default']));
    }

    public function testRouteParams(): void
    {
        $dispatched = new Dispatched(1, null, ['id' => 10, 'slug' => 'hello']);
        $req = $this->makeRequest(attributes: [Dispatched::class => $dispatched]);
        self::assertSame(['id' => 10, 'slug' => 'hello'], $req->route());
        self::assertSame(10, $req->route('id'));
        self::assertSame('default', $req->route('missing', 'default'));
    }

    public function testRouteReturnsDefaultWhenNoDispatched(): void
    {
        $req = $this->makeRequest();
        self::assertNull($req->route());
        self::assertSame('default', $req->route('id', 'default'));
    }

    public function testHeaderCookieAndServer(): void
    {
        $req = $this->makeRequest(
            headers: ['X-Token' => 'abc'],
            cookies: ['session' => 's1'],
            server: ['REQUEST_URI' => '/foo']
        );
        self::assertSame('abc', $req->header('X-Token'));
        self::assertSame('default', $req->header('missing', 'default'));
        self::assertSame('s1', $req->cookie('session'));
        self::assertTrue($req->hasCookie('session'));
        self::assertFalse($req->hasCookie('missing'));
        self::assertSame('/foo', $req->server('REQUEST_URI'));
    }

    public function testHasChecksInputData(): void
    {
        $req = $this->makeRequest(queryParams: ['name' => 'x']);
        self::assertTrue($req->has('name'));
        self::assertFalse($req->has('missing'));
    }

    public function testIsMethodIsCaseInsensitive(): void
    {
        $req = $this->makeRequest(method: 'POST');
        self::assertTrue($req->isMethod('post'));
        self::assertTrue($req->isMethod('POST'));
        self::assertFalse($req->isMethod('GET'));
    }

    public function testPathAndGetPathInfo(): void
    {
        $req = $this->makeRequest(path: '/foo/bar');
        self::assertSame('foo/bar', $req->path());
        self::assertSame('/foo/bar', $req->getPathInfo());
    }

    public function testRootPath(): void
    {
        $req = $this->makeRequest(path: '/');
        self::assertSame('/', $req->path());
        self::assertSame('/', $req->getPathInfo());
    }

    public function testUrlAndQueryString(): void
    {
        $req = $this->makeRequest(path: '/foo', query: 'b=2&a=1');
        self::assertSame('https://example.com/foo', $req->url());
        self::assertSame('a=1&b=2', $req->getQueryString());
    }

    public function testFullUrlWithQuery(): void
    {
        $req = $this->makeRequest(path: '/foo', query: 'b=2&a=1');
        self::assertSame('https://example.com/foo?a=1&b=2', $req->fullUrl());
    }

    public function testFullUrlWithoutQueryShouldNotHaveTrailingQuestionMark(): void
    {
        $req = $this->makeRequest(path: '/foo');
        // 期望：没有查询参数时不应出现尾随的 '?'
        self::assertSame('https://example.com/foo', $req->fullUrl());
    }

    public function testNormalizeQueryString(): void
    {
        $req = $this->makeRequest();
        self::assertSame('', $req->normalizeQueryString(''));
        self::assertSame('a=1&b=2', $req->normalizeQueryString('b=2&a=1'));
        self::assertSame('q=hello%20world', $req->normalizeQueryString('q=hello+world'));
    }

    public function testMagicPropertiesStoredInContext(): void
    {
        $req = $this->makeRequest();
        $req->foo = 'bar';
        self::assertSame('bar', $req->foo);
        $req->foo = fn () => 'lazy';
        self::assertSame('lazy', $req->foo);
    }

    public function testForwardsPsrMethodsToUnderlyingRequest(): void
    {
        $req = $this->makeRequest();
        self::assertSame('1.1', $req->getProtocolVersion());
        self::assertSame('https', $req->getUri()->getScheme());
        self::assertSame('GET', $req->getMethod());
    }

    public function testCallUnknownMethodThrowsBadMethodCallException(): void
    {
        // call() 在底层 request 不存在目标方法时抛出 BadMethodCallException
        $req = $this->makeRequest();
        $method = new ReflectionMethod($req, 'call');
        $this->expectException(BadMethodCallException::class);
        $method->invoke($req, 'noSuchMethod', []);
    }

    protected function makeRequest(
        string $method = 'GET',
        string $path = '/foo',
        string $query = '',
        array $queryParams = [],
        array $parsedBody = [],
        array $headers = [],
        array $cookies = [],
        array $server = [],
        array $attributes = []
    ): Request {
        $uri = (new Uri())
            ->withScheme('https')
            ->withHost('example.com')
            ->withPath($path)
            ->withQuery($query);
        $sr = ServerRequest::create([
            'method' => $method,
            'uri' => $uri,
            'header' => $headers,
            'rawBody' => null,
            'protocolVersion' => '1.1',
            'server' => $server,
            'query' => $queryParams,
            'post' => $parsedBody,
            'cookie' => $cookies,
        ]);
        foreach ($attributes as $key => $value) {
            $sr = $sr->withAttribute($key, $value);
        }
        $this->context->set(ServerRequestInterface::class, $sr);
        return new Request($this->context);
    }
}
