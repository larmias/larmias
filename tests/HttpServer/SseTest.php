<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use Larmias\Contracts\Http\ResponseInterface as HttpResponseInterface;
use Larmias\HttpServer\Emitter\SseEmitter;
use Larmias\HttpServer\Handler\SseHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SseTest extends TestCase
{
    public function testHandlerWriteSendsRawData(): void
    {
        $httpResponse = $this->createMock(HttpResponseInterface::class);
        $httpResponse->expects(self::once())->method('write')->with('raw-data')->willReturn(true);

        $handler = new SseHandler($httpResponse);
        self::assertTrue($handler->write('raw-data'));
        self::assertFalse($handler->isEnd());
    }

    public function testHandlerSendWrapsDataAsServerSentEvents(): void
    {
        $captured = null;
        $httpResponse = $this->createMock(HttpResponseInterface::class);
        $httpResponse->method('write')->willReturnCallback(function (string $data) use (&$captured) {
            $captured = $data;
            return true;
        });

        $handler = new SseHandler($httpResponse);
        self::assertTrue($handler->send('hello'));
        self::assertSame("data: hello\n\n", $captured);
    }

    public function testHandlerSendWithArray(): void
    {
        $captured = null;
        $httpResponse = $this->createMock(HttpResponseInterface::class);
        $httpResponse->method('write')->willReturnCallback(function (string $data) use (&$captured) {
            $captured = $data;
            return true;
        });

        $handler = new SseHandler($httpResponse);
        $handler->send(['event' => 'update', 'data' => 'payload']);
        self::assertSame("event: update\ndata: payload\n\n", $captured);
    }

    public function testHandlerEndMarksEndAndSendsData(): void
    {
        $httpResponse = $this->createMock(HttpResponseInterface::class);
        $httpResponse->expects(self::once())->method('end')->with('bye');

        $handler = new SseHandler($httpResponse);
        self::assertFalse($handler->isEnd());
        $handler->end('bye');
        self::assertTrue($handler->isEnd());
    }

    public function testEmitterInitSetsHeaders(): void
    {
        $httpResponse = $this->createMock(HttpResponseInterface::class);
        $headers = [];
        $httpResponse->expects(self::exactly(4))->method('header')->willReturnCallback(
            function (string $name, mixed $value) use (&$headers, $httpResponse): HttpResponseInterface {
                $headers[$name] = $value;
                return $httpResponse;
            }
        );

        $emitter = new SseEmitter(function ($handler) {
        });
        $emitter->init($httpResponse);
        self::assertSame('no-cache', $headers['Cache-Control']);
    }

    public function testEmitterEmitInvokesCallbackWithHandler(): void
    {
        $httpResponse = $this->createMock(HttpResponseInterface::class);
        $httpResponse->method('header')->willReturnSelf();

        $received = null;
        $emitter = new SseEmitter(function (SseHandler $handler) use (&$received) {
            $received = $handler;
            $handler->send('hello');
        });
        $emitter->emit($httpResponse);

        self::assertInstanceOf(SseHandler::class, $received);
    }

    public function testHandlerStopsWritingAfterEnd(): void
    {
        $httpResponse = $this->createMock(HttpResponseInterface::class);
        $httpResponse->expects(self::once())->method('end')->with('');
        $handler = new SseHandler($httpResponse);

        $handler->end();

        self::assertFalse($handler->write('ignored'));
    }

    public function testEndStillClosesResponseAfterWriteFailure(): void
    {
        $httpResponse = $this->createMock(HttpResponseInterface::class);
        $httpResponse->expects(self::once())->method('write')->with('first')->willReturn(false);
        $httpResponse->expects(self::once())->method('end')->with('bye');
        $handler = new SseHandler($httpResponse);

        self::assertFalse($handler->write('first'));
        self::assertTrue($handler->isEnd());
        self::assertFalse($handler->write('second'));

        $handler->end('bye');
        $handler->end('again');
    }
}
