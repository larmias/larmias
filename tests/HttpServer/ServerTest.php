<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Dispatcher\DispatcherFactoryInterface;
use Larmias\Contracts\Http\RequestInterface;
use Larmias\Contracts\Http\ResponseInterface;
use Larmias\Contracts\Http\ResponseEmitterInterface;
use Larmias\Contracts\LoggerInterface;
use Larmias\Http\Message\ServerResponse;
use Larmias\Http\Message\Stream;
use Larmias\HttpServer\CoreMiddleware\HttpCoreMiddleware;
use Larmias\HttpServer\Events\HttpRequestEnd;
use Larmias\HttpServer\Server;
use LarmiasTest\HttpServer\Stub\MemoryContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ServerTest extends TestCase
{
    protected function setUp(): void
    {
        MemoryContext::reset();
    }

    public function testFallbackResponseIsEmittedWhenRequestCreationFails(): void
    {
        $rawResponse = $this->createMock(ResponseInterface::class);
        $emitter = $this->createMock(ResponseEmitterInterface::class);
        $emitter->expects(self::once())->method('emit')->with(
            self::callback(function (PsrResponseInterface $psrResponse) use ($rawResponse): bool {
                self::assertTrue($psrResponse instanceof ServerResponse);
                self::assertSame($rawResponse, $psrResponse->getRawResponse());
                self::assertSame(500, $psrResponse->getStatusCode());
                self::assertSame('Internal Server Error', (string)$psrResponse->getBody());
                return true;
            }),
            self::identicalTo($rawResponse),
            self::isTrue()
        );
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::never())->method('dispatch');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $server = $this->makeServer($events, $emitter, $logger);
        $request = $this->createMock(RequestInterface::class);
        $request->expects(self::any())->method('method')->willThrowException(new RuntimeException('bad request'));

        $server->onRequest($request, $rawResponse);
    }

    public function testResponseIsStillEmittedWhenRequestEndListenerThrows(): void
    {
        $rawResponse = $this->createMock(ResponseInterface::class);
        $emitter = $this->createMock(ResponseEmitterInterface::class);
        $emitter->expects(self::once())->method('emit')->with(
            self::callback(function (PsrResponseInterface $psrResponse): bool {
                self::assertSame('ok', (string)$psrResponse->getBody());
                return true;
            }),
            self::identicalTo($rawResponse),
            self::isTrue()
        );
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::exactly(2))->method('dispatch')->willReturnCallback(
            function (object $event): void {
                if ($event instanceof HttpRequestEnd) {
                    throw new RuntimeException('listener failed');
                }
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $server = $this->makeServer($events, $emitter, $logger);
        $request = $this->createMock(RequestInterface::class);
        $request->expects(self::any())->method('method')->willReturn('GET');
        $request->expects(self::any())->method('header')->willReturn([]);
        $request->expects(self::any())->method('rawBody')->willReturn('');
        $request->expects(self::any())->method('protocolVersion')->willReturn('1.1');
        $request->expects(self::any())->method('server')->willReturn([]);
        $request->expects(self::any())->method('query')->willReturn([]);
        $request->expects(self::any())->method('post')->willReturn([]);
        $request->expects(self::any())->method('cookie')->willReturn([]);
        $request->expects(self::any())->method('file')->willReturn([]);
        $request->expects(self::any())->method('schema')->willReturn('http');
        $request->expects(self::any())->method('path')->willReturn('/');
        $request->expects(self::any())->method('queryString')->willReturn('');

        $server->onRequest($request, $rawResponse);
    }

    protected function makeServer(EventDispatcherInterface $events, ResponseEmitterInterface $emitter, LoggerInterface $logger): Server
    {
        return new class(
            $this->createMock(ContainerInterface::class),
            $events,
            $emitter,
            $this->createMock(HttpCoreMiddleware::class),
            new MemoryContext(),
            $this->createMock(ConfigInterface::class),
            $this->createMock(DispatcherFactoryInterface::class),
            $logger
        ) extends Server {
            protected function runWithRequest(ServerRequestInterface $request): PsrResponseInterface
            {
                return (new ServerResponse())->withBody(Stream::create('ok'));
            }
        };
    }
}
