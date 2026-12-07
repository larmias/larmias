<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Codec\Protocol\FrameProtocol;
use Larmias\Contracts\Protocol\ProtocolException;
use Larmias\Support\ProtocolHandler;
use RuntimeException;

class ProtocolHandlerTest extends TestCase
{
    public function testHandleWithoutProtocol(): void
    {
        $handler = new ProtocolHandler();
        $received = [];

        $handler->handle('hello', function ($data) use (&$received) {
            $received[] = $data;
        });
        $handler->handle('', function ($data) use (&$received) {
            $received[] = $data;
        });

        $this->assertSame(['hello', ''], $received);
        $this->assertNull($handler->getProtocol());
        $this->assertSame(0, $handler->getMaxPackageSize());
    }

    public function testFrameProtocolHandler(): void
    {
        $protocol = new FrameProtocol();
        $handler = new ProtocolHandler($protocol);
        $received = [];

        foreach (['hello', 'world', ''] as $payload) {
            $handler->handle($protocol->pack($payload), function ($data) use (&$received) {
                $received[] = $data;
            });
        }

        $this->assertSame(['hello', 'world', ''], $received);
        $this->assertSame($protocol, $handler->getProtocol());
    }

    public function testPartialPackageIsBuffered(): void
    {
        $protocol = new FrameProtocol();
        $handler = new ProtocolHandler($protocol);
        $received = [];
        $callback = static function ($data) use (&$received) {
            $received[] = $data;
        };
        $packed = $protocol->pack('hello');

        $handler->handle(substr($packed, 0, 2), $callback);
        $handler->handle(substr($packed, 2), $callback);

        $this->assertSame(['hello'], $received);
    }

    public function testMultiplePackagesInOneChunk(): void
    {
        $protocol = new FrameProtocol();
        $handler = new ProtocolHandler($protocol);
        $received = [];

        $handler->handle($protocol->pack('one') . $protocol->pack('two'), function ($data) use (&$received) {
            $received[] = $data;
        });

        $this->assertSame(['one', 'two'], $received);
    }

    public function testSetProtocolAndMaxPackageSize(): void
    {
        $protocol = new FrameProtocol();
        $handler = new ProtocolHandler();

        $handler->setProtocol($protocol);
        $handler->setMaxPackageSize(1024);

        $this->assertSame($protocol, $handler->getProtocol());
        $this->assertSame(1024, $handler->getMaxPackageSize());

        $received = [];
        $handler->handle($protocol->pack('ok'), function ($data) use (&$received) {
            $received[] = $data;
        });
        $this->assertSame(['ok'], $received);
    }

    public function testMaxPackageSizeViolationThrows(): void
    {
        $protocol = new FrameProtocol();
        $handler = new ProtocolHandler($protocol, 4);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Error package length = 9');

        $handler->handle($protocol->pack('hello'), static function () {
        });
    }

    public function testExceptionHandlerReceivesExceptionAndRawData(): void
    {
        $protocol = new FrameProtocol();
        $handler = new ProtocolHandler($protocol, 4);
        $captured = [];
        $data = $protocol->pack('hello');

        $handler->whenException(static function ($exception, $raw) use (&$captured) {
            $captured = [$exception, $raw];
        });
        $handler->handle($data, static function () {
        });

        $this->assertInstanceOf(ProtocolException::class, $captured[0]);
        $this->assertSame($data, $captured[1]);
    }

    public function testCallbackExceptionIsPropagatedWithoutHandler(): void
    {
        $handler = new ProtocolHandler();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('callback failed');

        $handler->handle('data', static function () {
            throw new RuntimeException('callback failed');
        });
    }

    public function testCallbackExceptionCanBeHandled(): void
    {
        $handler = new ProtocolHandler();
        $handler->whenException(static function ($exception) use (&$message) {
            $message = $exception->getMessage();
        });

        $handler->handle('data', static function () {
            throw new RuntimeException('handled');
        });

        $this->assertSame('handled', $message);
    }
}
