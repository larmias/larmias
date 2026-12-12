<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole;

use BadMethodCallException;
use Larmias\Engine\Swoole\Http\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Stringable;
use Swoole\Http\Cookie;
use Swoole\Http\Response as SwooleResponse;
use Swoole\SendFile;
use Swoole\WebSocket\Frame;

if (! class_exists(Cookie::class)) {
    require_once dirname(__DIR__, 3) . '/vendor/swoole/ide-helper/src/swoole/Swoole/Http/Cookie.php';
}
if (! class_exists(Frame::class)) {
    require_once dirname(__DIR__, 3) . '/vendor/swoole/ide-helper/src/swoole/Swoole/WebSocket/Frame.php';
}
if (! defined('SWOOLE_HTTP2_ERROR_NO_ERROR')) {
    require_once dirname(__DIR__, 3) . '/vendor/swoole/ide-helper/src/swoole/constants.php';
}
if (! class_exists(SwooleResponse::class)) {
    require_once dirname(__DIR__, 3) . '/vendor/swoole/ide-helper/src/swoole/Swoole/Http/Response.php';
}

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class HttpResponseTest extends TestCase
{
    public function testWritesHeadersStatusCookiesAndBody(): void
    {
        $swooleResponse = new TestSwooleResponse();
        $response = new Response($swooleResponse);

        self::assertSame($response, $response->header('X-Test', 'yes'));
        self::assertSame($response, $response->withHeaders([
            'X-Multi' => ['a', 'b'],
            'X-One' => '1',
        ]));
        self::assertSame($response, $response->status(201, 'Created'));
        self::assertSame($response, $response->cookie('token', 'abc', 10, '/', 'example.com', true, false, 'Lax'));
        self::assertTrue($response->write('chunk'));
        $response->sendFile('/tmp/file.txt', 1, 2);
        $response->end('done');

        self::assertSame([
            ['X-Test', 'yes'],
            ['X-Multi', 'a'],
            ['X-Multi', 'b'],
            ['X-One', '1'],
        ], $swooleResponse->headers);
        self::assertSame([201, 'Created'], $swooleResponse->status);
        self::assertSame(['token', 'abc', 10, '/', 'example.com', true, false, 'Lax'], $swooleResponse->cookies[0]);
        self::assertSame(['chunk'], $swooleResponse->writes);
        self::assertSame(['/tmp/file.txt', 1, 2], $swooleResponse->sentFiles[0]);
        self::assertSame(['done'], $swooleResponse->ends);
        self::assertSame($swooleResponse, $response->getSwooleResponse());
    }

    /**
     * @dataProvider unsupportedMethodProvider
     */
    public function testUnsupportedReadMethodsThrow(string $method): void
    {
        $response = new Response(new TestSwooleResponse());

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage($method . ' not implement.');

        $response->{$method}('X-Test');
    }

    public static function unsupportedMethodProvider(): array
    {
        return [
            ['withoutHeader'],
            ['hasHeader'],
            ['getHeader'],
        ];
    }

    public function testOtherUnsupportedMethodsThrow(): void
    {
        $response = new Response(new TestSwooleResponse());

        foreach (['getHeaders', 'getStatusCode', 'getReason'] as $method) {
            try {
                $response->{$method}();
                self::fail($method . ' should throw.');
            } catch (BadMethodCallException $e) {
                self::assertSame($method . ' not implement.', $e->getMessage());
            }
        }
    }
}

class TestSwooleResponse extends SwooleResponse
{
    public array $headers = [];

    public array $cookies = [];

    public array $writes = [];

    public array $sentFiles = [];

    public array $ends = [];

    public array $status = [];

    public function header(string $key, array|string|Stringable $value, bool $format = true): bool
    {
        $this->headers[] = [$key, $value];
        return true;
    }

    public function status(int $http_code, string $reason = ''): bool
    {
        $this->status = [$http_code, $reason];
        return true;
    }

    public function cookie(
        Cookie|string $name,
        string $value = '',
        int $expires = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httponly = false,
        string $samesite = '',
        string $priority = '',
        bool $partitioned = false
    ): bool {
        $this->cookies[] = [$name, $value, $expires, $path, $domain, $secure, $httponly, $samesite];
        return true;
    }

    public function write(string $content): bool
    {
        $this->writes[] = $content;
        return true;
    }

    public function sendfile(SendFile|string $filename, int $offset = 0, int $length = 0, bool $delete_file = false): bool
    {
        $this->sentFiles[] = [(string) $filename, $offset, $length];
        return true;
    }

    public function end(?string $content = null): bool
    {
        $this->ends[] = $content;
        return true;
    }
}
