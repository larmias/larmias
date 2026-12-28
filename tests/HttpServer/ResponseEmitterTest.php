<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use Larmias\Contracts\Http\ResponseInterface as HttpResponseInterface;
use Larmias\Http\Message\Cookie;
use Larmias\Http\Message\ServerResponse;
use Larmias\Http\Message\Stream\FileStream;
use Larmias\HttpServer\Handler\SseHandler;
use Larmias\HttpServer\Message\Response;
use Larmias\HttpServer\ResponseEmitter;
use LarmiasTest\HttpServer\Stub\MemoryContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ResponseEmitterTest extends TestCase
{
    public function testFileResponseSendsCookiesBeforeTheFile(): void
    {
        $psrResponse = (new ServerResponse())
            ->withCookie(new Cookie('token', 'abc'))
            ->withBody(new FileStream(__FILE__));
        $response = $this->createMock(HttpResponseInterface::class);
        $response->method('withHeaders')->willReturnSelf();
        $response->method('status')->willReturnSelf();
        $response->expects(self::once())
            ->method('cookie')
            ->with('token', 'abc', 0, '/', '', false, true, null)
            ->willReturnSelf();
        $response->expects(self::once())->method('sendFile')->with(__FILE__);
        $response->expects(self::never())->method('end');

        (new ResponseEmitter())->emit($psrResponse, $response);
    }

    public function testHeadFileResponseDoesNotSendTheFileBody(): void
    {
        $psrResponse = (new ServerResponse())->withBody(new FileStream(__FILE__));
        $response = $this->createMock(HttpResponseInterface::class);
        $response->method('withHeaders')->willReturnSelf();
        $response->method('status')->willReturnSelf();
        $response->expects(self::never())->method('sendFile');
        $response->expects(self::once())->method('end')->with('');

        (new ResponseEmitter())->emit($psrResponse, $response, false);
    }

    public function testSseResponseAppliesMiddlewareMetadataAndStreamsData(): void
    {
        MemoryContext::reset();
        $context = new MemoryContext();
        $context->set(PsrResponseInterface::class, new ServerResponse());
        $psrResponse = (new Response($context))
            ->sse(static function (SseHandler $handler): void {
                $handler->send('hello');
            })
            ->withHeader('X-Trace-Id', 'trace-1')
            ->withHeader('Access-Control-Allow-Origin', 'https://example.com')
            ->withHeader('Content-Length', '0');

        $response = $this->createMock(HttpResponseInterface::class);
        $appliedHeaders = [];
        $response->method('header')->willReturnSelf();
        $response->expects(self::once())
            ->method('withHeaders')
            ->willReturnCallback(static function (array $headers) use ($response, &$appliedHeaders) {
                $appliedHeaders = $headers;
                return $response;
            });
        $response->expects(self::once())->method('status')->with(200, 'OK')->willReturnSelf();
        $response->expects(self::once())->method('write')->with("data: hello\n\n")->willReturn(true);
        $response->expects(self::never())->method('end');

        (new ResponseEmitter())->emit($psrResponse, $response);

        self::assertSame(['trace-1'], $appliedHeaders['X-Trace-Id'] ?? null);
        self::assertSame(['https://example.com'], $appliedHeaders['Access-Control-Allow-Origin'] ?? null);
        self::assertArrayNotHasKey('Content-Length', $appliedHeaders);
    }

    public function testSseResponseAppliedBeforeHeadersCopiedByWithHeaderMiddleware(): void
    {
        MemoryContext::reset();
        $context = new MemoryContext();
        $context->set(PsrResponseInterface::class, new ServerResponse());
        $psrResponse = (new Response($context))
            ->sse(static function (SseHandler $handler): void {
                $handler->send('hello');
            });
        // 模拟 TraceIdMiddleware 这类处理响应头的中间件
        $psrResponse = $psrResponse->withHeader('X-Trace-Id', 'trace-2');

        $response = $this->createMock(HttpResponseInterface::class);
        $response->method('header')->willReturnSelf();
        $response->method('withHeaders')->willReturnSelf();
        $response->method('status')->willReturnSelf();
        $response->expects(self::once())->method('write')->with("data: hello\n\n")->willReturn(true);
        $response->expects(self::never())->method('end');

        (new ResponseEmitter())->emit($psrResponse, $response);
    }
}
