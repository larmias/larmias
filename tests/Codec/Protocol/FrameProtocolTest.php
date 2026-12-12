<?php

declare(strict_types=1);

namespace LarmiasTest\Codec\Protocol;

use Larmias\Codec\Protocol\FrameProtocol;
use Larmias\Contracts\PackerInterface;
use Larmias\Contracts\Protocol\ProtocolException;
use Larmias\Contracts\ProtocolInterface;
use Larmias\Support\ProtocolHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FrameProtocolTest extends TestCase
{
    public function testImplementsInterfaces(): void
    {
        $protocol = new FrameProtocol();

        $this->assertInstanceOf(PackerInterface::class, $protocol);
        $this->assertInstanceOf(ProtocolInterface::class, $protocol);
        $this->assertSame(4, FrameProtocol::HEADER_SIZE);
    }

    public function testPackAndUnpack(): void
    {
        $protocol = new FrameProtocol();

        foreach (['hello', '', '中文', str_repeat('x', 1000)] as $payload) {
            $packed = $protocol->pack($payload);
            $this->assertSame(strlen($payload) + 4, strlen($packed));
            $this->assertSame($payload, $protocol->unpack($packed));
            $this->assertSame(strlen($packed), $protocol->input($packed));
        }
    }

    public function testPackCastsScalarToString(): void
    {
        $protocol = new FrameProtocol();

        $this->assertSame('123', $protocol->unpack($protocol->pack(123)));
        $this->assertSame('1.5', $protocol->unpack($protocol->pack(1.5)));
    }

    public function testInputWaitsForCompleteHeader(): void
    {
        $protocol = new FrameProtocol();

        $this->assertSame(0, $protocol->input(''));
        $this->assertSame(0, $protocol->input('abc'));
    }

    public function testInputReadsOnlyHeader(): void
    {
        $protocol = new FrameProtocol();
        $packed = $protocol->pack('hello') . 'extra bytes';

        $this->assertSame(9, $protocol->input($packed));
    }

    public function testInputRejectsLengthSmallerThanHeader(): void
    {
        $protocol = new FrameProtocol();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid package length = 3');

        $protocol->input(pack('N', 3));
    }

    public function testProtocolHandlerRejectsInvalidLength(): void
    {
        $handler = new ProtocolHandler(new FrameProtocol());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid package length = 3');

        $handler->handle(pack('N', 3), static function () {
        });
    }

    public function testProtocolHandlerMaxPackageSize(): void
    {
        $protocol = new FrameProtocol();
        $handler = new ProtocolHandler($protocol, 5);

        $this->expectException(ProtocolException::class);
        $handler->handle($protocol->pack('hello'), static function () {
        });
    }
}
