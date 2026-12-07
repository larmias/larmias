<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole;

use Larmias\Engine\Swoole\Http\Request;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Http\Request as SwooleRequest;

if (!class_exists(SwooleRequest::class)) {
    require_once dirname(__DIR__, 3) . '/vendor/swoole/ide-helper/src/swoole/Swoole/Http/Request.php';
}

class HttpRequestTest extends TestCase
{
    public function testReadsRequestData(): void
    {
        $swooleRequest = new TestSwooleRequest();
        $swooleRequest->header = ['content-type' => 'application/x-www-form-urlencoded'];
        $swooleRequest->get = ['page' => '1'];
        $swooleRequest->post = ['name' => 'larmias'];
        $swooleRequest->server = [
            'server_protocol' => 'HTTP/1.1',
            'query_string' => 'page=1',
            'request_uri' => '/users?page=1',
        ];
        $swooleRequest->cookie = ['token' => 'abc'];
        $swooleRequest->files = ['avatar' => ['name' => 'a.png']];
        $swooleRequest->method = 'POST';
        $swooleRequest->data = "POST /users?page=1 HTTP/1.1\r\nHost: localhost\r\n\r\nname=larmias";
        $swooleRequest->content = 'name=larmias';

        $request = new Request($swooleRequest);

        self::assertSame('application/x-www-form-urlencoded', $request->header('content-type'));
        self::assertSame('default', $request->header('missing', 'default'));
        self::assertSame('1', $request->query('page'));
        self::assertSame('larmias', $request->post('name'));
        self::assertSame('abc', $request->cookie('token'));
        self::assertSame(['name' => 'a.png'], $request->file('avatar'));
        self::assertSame($swooleRequest->files, $request->file());
        self::assertSame("POST /users?page=1 HTTP/1.1\r\nHost: localhost", $request->rawHeader());
        self::assertSame('name=larmias', $request->rawBody());
        self::assertSame('POST', $request->method());
        self::assertSame('/users?page=1', $request->uri());
        self::assertSame('http', $request->schema());
        self::assertSame('1.1', $request->protocolVersion());
        self::assertSame('/users', $request->path());
        self::assertSame('page=1', $request->queryString());
    }

    public function testJsonPostBodyIsDecodedWithCharsetContentType(): void
    {
        $swooleRequest = new TestSwooleRequest();
        $swooleRequest->header = ['content-type' => 'application/json; charset=utf-8'];
        $swooleRequest->post = [];
        $swooleRequest->content = '{"name":"larmias","nested":{"id":1}}';

        $request = new Request($swooleRequest);

        self::assertSame('larmias', $request->post('name'));
        self::assertSame(1, $request->post('nested.id'));
        self::assertSame(['name' => 'larmias', 'nested' => ['id' => 1]], $request->post());
    }

    public function testInvalidJsonPostBodyReturnsDefaultInsteadOfThrowing(): void
    {
        $swooleRequest = new TestSwooleRequest();
        $swooleRequest->header = ['content-type' => 'application/json'];
        $swooleRequest->content = '{invalid-json';

        $request = new Request($swooleRequest);

        self::assertSame('default', $request->post('name', 'default'));
        self::assertSame([], $request->post());
    }

    public function testMalformedRawRequestDataAndProtocolAreHandled(): void
    {
        $swooleRequest = new TestSwooleRequest();
        $swooleRequest->data = 'GET / HTTP/1.1';
        $swooleRequest->content = false;
        $swooleRequest->method = false;
        $swooleRequest->server = [
            'server_protocol' => 'BROKEN',
            'request_uri' => '://bad-uri',
        ];

        $request = new Request($swooleRequest);

        self::assertSame('GET / HTTP/1.1', $request->rawHeader());
        self::assertSame('', $request->rawBody());
        self::assertSame('', $request->method());
        self::assertSame('', $request->protocolVersion());
        self::assertSame('://bad-uri', $request->path());
    }

    public function testMissingProtocolReturnsEmptyStrings(): void
    {
        $swooleRequest = new TestSwooleRequest();
        $swooleRequest->server = [];

        $request = new Request($swooleRequest);

        self::assertSame('', $request->schema());
        self::assertSame('', $request->protocolVersion());
        self::assertSame('', $request->uri());
    }

    public function testSessionIsNotImplemented(): void
    {
        $request = new Request(new TestSwooleRequest());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('session not implement.');

        $request->session();
    }
}

class TestSwooleRequest extends SwooleRequest
{
    public string|false $content = '';

    public string|false $data = '';

    public string|false $method = 'GET';

    public function __construct()
    {
        $this->header = [];
        $this->server = [];
        $this->cookie = [];
        $this->get = [];
        $this->files = [];
        $this->post = [];
    }

    public function getContent(): string|false
    {
        return $this->content;
    }

    public function rawContent(): string|false
    {
        return $this->content;
    }

    public function getData(): string|false
    {
        return $this->data;
    }

    public function getMethod(): string|false
    {
        return $this->method;
    }
}
