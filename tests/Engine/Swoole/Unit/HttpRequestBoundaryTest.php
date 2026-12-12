<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Engine\Swoole\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Swoole\Http\Request as SwooleRequest;

if (! class_exists(SwooleRequest::class)) {
    require_once dirname(__DIR__, 3) . '/vendor/swoole/ide-helper/src/swoole/Swoole/Http/Request.php';
}

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class HttpRequestBoundaryTest extends TestCase
{
    /**
     * @dataProvider jsonContentTypeProvider
     */
    public function testJsonContentTypeVariantsAreDecoded(string $contentType): void
    {
        $swooleRequest = new BoundarySwooleRequest();
        $swooleRequest->header = ['content-type' => $contentType];
        $swooleRequest->body = '{"a":1}';

        $request = new Request($swooleRequest);
        self::assertSame(1, $request->post('a'), 'Failed to decode JSON for content-type: ' . $contentType);
    }

    public static function jsonContentTypeProvider(): array
    {
        return [
            'standard' => ['application/json; charset=utf-8'],
            'no-space' => ['application/json;charset=utf-8'],
            'space-before-semicolon' => ['application/json ; charset=utf-8'],
            'uppercase-with-space' => [' Application/JSON ; charset=UTF-8'],
        ];
    }

    public function testNonJsonContentTypeUsesRawPost(): void
    {
        $swooleRequest = new BoundarySwooleRequest();
        $swooleRequest->header = ['content-type' => 'application/x-www-form-urlencoded'];
        $swooleRequest->post = ['name' => 'larmias'];

        $request = new Request($swooleRequest);
        self::assertSame('larmias', $request->post('name'));
    }

    public function testInvalidJsonReturnsDefault(): void
    {
        $swooleRequest = new BoundarySwooleRequest();
        $swooleRequest->header = ['content-type' => 'application/json'];
        $swooleRequest->body = '{bad';

        $request = new Request($swooleRequest);
        self::assertSame('default', $request->post('a', 'default'));
        self::assertSame([], $request->post());
    }

    public function testUriCombinesPathAndQuery(): void
    {
        $swooleRequest = new BoundarySwooleRequest();
        $swooleRequest->server = [
            'request_uri' => '/path?x=1&y=2',
            'query_string' => 'x=1&y=2',
        ];

        $request = new Request($swooleRequest);
        self::assertSame('/path', $request->path());
        self::assertSame('x=1&y=2', $request->queryString());
        self::assertSame('/path?x=1&y=2', $request->uri());
    }

    public function testUriWithoutQuery(): void
    {
        $swooleRequest = new BoundarySwooleRequest();
        $swooleRequest->server = ['request_uri' => '/path', 'query_string' => ''];

        $request = new Request($swooleRequest);
        self::assertSame('/path', $request->uri());
    }
}

class BoundarySwooleRequest extends SwooleRequest
{
    public string $body = '';

    public function __construct()
    {
        $this->header = [];
        $this->server = [];
        $this->cookie = [];
        $this->get = [];
        $this->post = [];
        $this->files = [];
    }

    public function getContent(): false|string
    {
        return $this->body;
    }

    public function getMethod(): false|string
    {
        return 'POST';
    }

    public function getData(): false|string
    {
        return '';
    }
}
