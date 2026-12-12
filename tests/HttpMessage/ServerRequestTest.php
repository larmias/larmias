<?php

declare(strict_types=1);

namespace LarmiasTest\HttpMessage;

use InvalidArgumentException;
use Larmias\Contracts\Http\RequestInterface;
use Larmias\Http\Message\ServerRequest;
use Larmias\Http\Message\UploadedFile;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ServerRequestTest extends TestCase
{
    public function testCreate(): void
    {
        $params = [
            'method' => 'POST',
            'uri' => '/test',
            'header' => ['content-type' => 'application/json'],
            'rawBody' => '{"test": "data"}',
            'protocolVersion' => '1.1',
            'server' => ['REQUEST_METHOD' => 'POST'],
            'query' => ['q' => 'search'],
            'post' => ['name' => 'test'],
            'cookie' => ['session' => 'abc123'],
            'file' => [
                'upload' => [
                    'tmp_name' => '/tmp/test',
                    'size' => 100,
                    'error' => 0,
                    'name' => 'test.txt',
                    'type' => 'text/plain',
                ],
            ],
        ];

        $serverRequest = ServerRequest::create($params);
        $this->assertInstanceOf(ServerRequest::class, $serverRequest);
        $this->assertEquals('POST', $serverRequest->getMethod());
        $this->assertEquals(['REQUEST_METHOD' => 'POST'], $serverRequest->getServerParams());
        $this->assertEquals(['q' => 'search'], $serverRequest->getQueryParams());
        $this->assertEquals(['name' => 'test'], $serverRequest->getParsedBody());
        $this->assertEquals(['session' => 'abc123'], $serverRequest->getCookieParams());
        $this->assertCount(1, $serverRequest->getUploadedFiles());
        $this->assertInstanceOf(UploadedFile::class, $serverRequest->getUploadedFiles()['upload']);
    }

    public function testCreateWithMultipleFiles(): void
    {
        $params = [
            'method' => 'POST',
            'uri' => '/test',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'file' => [
                'uploads' => [
                    [
                        'tmp_name' => '/tmp/test1',
                        'size' => 100,
                        'error' => 0,
                        'name' => 'test1.txt',
                        'type' => 'text/plain',
                    ],
                    [
                        'tmp_name' => '/tmp/test2',
                        'size' => 200,
                        'error' => 0,
                        'name' => 'test2.txt',
                        'type' => 'text/plain',
                    ],
                ],
            ],
        ];

        $serverRequest = ServerRequest::create($params);
        $files = $serverRequest->getUploadedFiles();
        $this->assertCount(2, $files['uploads']);
        $this->assertInstanceOf(UploadedFile::class, $files['uploads'][0]);
        $this->assertInstanceOf(UploadedFile::class, $files['uploads'][1]);
    }

    public function testLoadFromRequest(): void
    {
        $mockRequest = Mockery::mock(RequestInterface::class);
        $mockRequest->shouldReceive('method')->andReturn('GET');
        $mockRequest->shouldReceive('header')->andReturn(['host' => 'example.com']);
        $mockRequest->shouldReceive('rawBody')->andReturn('');
        $mockRequest->shouldReceive('protocolVersion')->andReturn('1.1');
        $mockRequest->shouldReceive('schema')->andReturn('https');
        $mockRequest->shouldReceive('path')->andReturn('/test');
        $mockRequest->shouldReceive('queryString')->andReturn('param=value');
        $mockRequest->shouldReceive('server')->andReturn(['REQUEST_METHOD' => 'GET']);
        $mockRequest->shouldReceive('query')->andReturn(['param' => 'value']);
        $mockRequest->shouldReceive('post')->andReturn([]);
        $mockRequest->shouldReceive('cookie')->andReturn(['session' => 'abc123']);
        $mockRequest->shouldReceive('file')->andReturn([]);

        $serverRequest = ServerRequest::loadFromRequest($mockRequest);

        $this->assertInstanceOf(ServerRequest::class, $serverRequest);
        $this->assertEquals('GET', $serverRequest->getMethod());
        $this->assertEquals('https://example.com/test?param=value', (string) $serverRequest->getUri());
    }

    public function testGetServerParams(): void
    {
        $serverRequest = ServerRequest::create([
            'method' => 'GET',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'server' => ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com'],
        ]);

        $serverParams = $serverRequest->getServerParams();
        $this->assertEquals(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com'], $serverParams);
    }

    public function testGetCookieParams(): void
    {
        $cookies = ['session' => 'abc123', 'lang' => 'en'];
        $serverRequest = ServerRequest::create([
            'method' => 'GET',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'cookie' => $cookies,
        ]);

        $this->assertEquals($cookies, $serverRequest->getCookieParams());
    }

    public function testWithCookieParams(): void
    {
        $serverRequest = ServerRequest::create([
            'method' => 'GET',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'cookie' => ['session' => 'old'],
        ]);

        $newCookies = ['session' => 'new', 'lang' => 'en'];
        $newRequest = $serverRequest->withCookieParams($newCookies);

        $this->assertNotSame($serverRequest, $newRequest);
        $this->assertEquals(['session' => 'old'], $serverRequest->getCookieParams());
        $this->assertEquals($newCookies, $newRequest->getCookieParams());
    }

    public function testGetQueryParams(): void
    {
        $queryParams = ['page' => '1', 'limit' => '10'];
        $serverRequest = ServerRequest::create([
            'method' => 'GET',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'query' => $queryParams,
        ]);

        $this->assertEquals($queryParams, $serverRequest->getQueryParams());
    }

    public function testWithQueryParams(): void
    {
        $serverRequest = ServerRequest::create([
            'method' => 'GET',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'query' => ['page' => '1'],
        ]);

        $newQuery = ['page' => '2', 'limit' => '20'];
        $newRequest = $serverRequest->withQueryParams($newQuery);

        $this->assertNotSame($serverRequest, $newRequest);
        $this->assertEquals(['page' => '1'], $serverRequest->getQueryParams());
        $this->assertEquals($newQuery, $newRequest->getQueryParams());
    }

    public function testGetUploadedFiles(): void
    {
        $files = [
            'file1' => [
                'tmp_name' => '/tmp/file1',
                'size' => 100,
                'error' => 0,
                'name' => 'file1.txt',
                'type' => 'text/plain',
            ],
        ];

        $serverRequest = ServerRequest::create([
            'method' => 'POST',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'file' => $files,
        ]);

        $uploadedFiles = $serverRequest->getUploadedFiles();
        $this->assertCount(1, $uploadedFiles);
        $this->assertInstanceOf(UploadedFile::class, $uploadedFiles['file1']);
    }

    public function testWithUploadedFiles(): void
    {
        $serverRequest = ServerRequest::create([
            'method' => 'POST',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'file' => [],
        ]);

        $newFiles = [
            'file1' => new UploadedFile('/tmp/file', 100, 0, 'file.txt', 'text/plain'),
        ];

        $newRequest = $serverRequest->withUploadedFiles($newFiles);

        $this->assertNotSame($serverRequest, $newRequest);
        $this->assertEmpty($serverRequest->getUploadedFiles());
        $this->assertEquals($newFiles, $newRequest->getUploadedFiles());
    }

    public function testGetParsedBody(): void
    {
        $post = ['name' => 'test', 'email' => 'test@example.com'];
        $serverRequest = ServerRequest::create([
            'method' => 'POST',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'post' => $post,
        ]);

        $this->assertEquals($post, $serverRequest->getParsedBody());
    }

    public function testWithParsedBody(): void
    {
        $serverRequest = ServerRequest::create([
            'method' => 'POST',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'post' => ['old' => 'value'],
        ]);

        $newBody = ['new' => 'value'];
        $newRequest = $serverRequest->withParsedBody($newBody);

        $this->assertNotSame($serverRequest, $newRequest);
        $this->assertEquals(['old' => 'value'], $serverRequest->getParsedBody());
        $this->assertEquals($newBody, $newRequest->getParsedBody());
    }

    public function testWithParsedBodyWithInvalidValue(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $serverRequest = ServerRequest::create([
            'method' => 'POST',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'post' => [],
        ]);

        $serverRequest->withParsedBody('invalid');
    }

    public function testGetAttributes(): void
    {
        $serverRequest = ServerRequest::create([
            'method' => 'GET',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
        ]);

        $this->assertEquals([], $serverRequest->getAttributes());
    }

    public function testGetAttribute(): void
    {
        $serverRequest = ServerRequest::create([
            'method' => 'GET',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
        ]);

        // 测试默认值
        $this->assertEquals('default', $serverRequest->getAttribute('missing', 'default'));

        // 设置属性后测试
        $newRequest = $serverRequest->withAttribute('test_attr', 'test_value');
        $this->assertEquals('test_value', $newRequest->getAttribute('test_attr'));
        $this->assertNull($newRequest->getAttribute('missing'));
    }

    public function testWithAttribute(): void
    {
        $serverRequest = ServerRequest::create([
            'method' => 'GET',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
        ]);

        $newRequest = $serverRequest->withAttribute('test_attr', 'test_value');

        $this->assertNotSame($serverRequest, $newRequest);
        $this->assertEmpty($serverRequest->getAttributes());
        $this->assertEquals(['test_attr' => 'test_value'], $newRequest->getAttributes());
        $this->assertEquals('test_value', $newRequest->getAttribute('test_attr'));
    }

    public function testWithoutAttribute(): void
    {
        $serverRequest = ServerRequest::create([
            'method' => 'GET',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
        ]);

        $withAttr = $serverRequest->withAttribute('test_attr', 'test_value');
        $withoutAttr = $withAttr->withoutAttribute('test_attr');

        $this->assertNotSame($withAttr, $withoutAttr);
        $this->assertEquals(['test_attr' => 'test_value'], $withAttr->getAttributes());
        $this->assertEquals([], $withoutAttr->getAttributes());
    }

    public function testImmutability(): void
    {
        $serverRequest = ServerRequest::create([
            'method' => 'GET',
            'uri' => '/',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
        ]);

        $modifiedRequest = $serverRequest
            ->withAttribute('attr1', 'value1')
            ->withCookieParams(['cookie' => 'value'])
            ->withQueryParams(['param' => 'value'])
            ->withParsedBody(['body' => 'value']);

        // 原始请求不应改变
        $this->assertEmpty($serverRequest->getAttributes());
        $this->assertEmpty($serverRequest->getCookieParams());
        $this->assertEmpty($serverRequest->getQueryParams());
        $this->assertEmpty($serverRequest->getParsedBody());

        // 修改后的请求应包含新值
        $this->assertEquals(['attr1' => 'value1'], $modifiedRequest->getAttributes());
        $this->assertEquals(['cookie' => 'value'], $modifiedRequest->getCookieParams());
        $this->assertEquals(['param' => 'value'], $modifiedRequest->getQueryParams());
        $this->assertEquals(['body' => 'value'], $modifiedRequest->getParsedBody());
    }

    public function testCreateWithPartialParams(): void
    {
        $request = ServerRequest::create(['method' => 'post']);

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/', (string) $request->getUri());
        $this->assertSame([], $request->getHeaders());
        $this->assertSame('1.1', $request->getProtocolVersion());
    }
}
