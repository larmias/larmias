<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use Larmias\Di\Container;
use Larmias\Http\Message\Response as PsrResponse;
use Larmias\Http\Message\ServerResponse;
use Larmias\HttpServer\Exceptions\Handler\ExceptionHandler;
use Larmias\HttpServer\Exceptions\HttpException;
use Larmias\HttpServer\Exceptions\HttpResponseException;
use Larmias\Routing\Exceptions\RouteMethodNotAllowedException;
use LarmiasTest\HttpServer\Stub\MemoryContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ExceptionTest extends TestCase
{
    public function testHttpExceptionDefaults(): void
    {
        $e = new HttpException();
        self::assertSame('http exception.', $e->getMessage());
        self::assertSame(500, $e->getStatusCode());
        self::assertSame([], $e->getHeaders());
    }

    public function testHttpExceptionCustomValues(): void
    {
        $e = new HttpException('not found', 404, ['X-Test' => '1']);
        self::assertSame('not found', $e->getMessage());
        self::assertSame(404, $e->getStatusCode());
        self::assertSame(['X-Test' => '1'], $e->getHeaders());
    }

    public function testHttpResponseExceptionHoldsResponse(): void
    {
        $response = new PsrResponse(201);
        $previous = new RuntimeException('previous');
        $e = new HttpResponseException($response, 'custom message', 7, $previous);

        self::assertSame($response, $e->getResponse());
        self::assertSame('custom message', $e->getMessage());
        self::assertSame(7, $e->getCode());
        self::assertSame($previous, $e->getPrevious());
    }

    public function testHttpResponseExceptionDefaults(): void
    {
        $response = new PsrResponse();
        $e = new HttpResponseException($response);

        self::assertSame('http response exception.', $e->getMessage());
        self::assertSame(0, $e->getCode());
        self::assertNull($e->getPrevious());
    }

    public function testMethodNotAllowedExceptionUses405AndAllowedMethods(): void
    {
        $e = new RouteMethodNotAllowedException('/users', 'POST', ['GET', 'HEAD']);

        self::assertSame(405, $e->getStatusCode());
        self::assertSame(['GET', 'HEAD'], $e->getAllowedMethods());
    }

    public function testExceptionHandlerRenders405WithAllowHeader(): void
    {
        MemoryContext::reset();
        $context = new MemoryContext();
        $context->set(PsrResponseInterface::class, new ServerResponse());

        $handler = new ExceptionHandler(new Container(), $context);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getHeaderLine')->with('accept')->willReturn('');
        $request->method('getQueryParams')->willReturn([]);
        $request->method('getParsedBody')->willReturn(null);
        $request->method('getServerParams')->willReturn([]);
        $request->method('getCookieParams')->willReturn([]);
        $request->method('getUploadedFiles')->willReturn([]);
        $request->method('getAttributes')->willReturn([]);

        $response = $handler->render($request, new RouteMethodNotAllowedException('/users', 'POST', ['GET', 'HEAD']));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET, HEAD', $response->getHeaderLine('Allow'));
    }
}
