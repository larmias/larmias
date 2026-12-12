<?php

declare(strict_types=1);

namespace LarmiasTest\Codec\Protocol;

use InvalidArgumentException;
use Larmias\Codec\Protocol\TextProtocol;
use Larmias\Contracts\ProtocolInterface;
use Larmias\Support\ProtocolHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class TextProtocolTest extends TestCase
{
    public function testDefaultEof(): void
    {
        $protocol = new TextProtocol();

        $this->assertInstanceOf(ProtocolInterface::class, $protocol);
        $this->assertSame("\n", $protocol->getEof());
        $this->assertSame("hello\n", $protocol->pack('hello'));
        $this->assertSame('hello', $protocol->unpack("hello\n"));
        $this->assertSame(6, $protocol->input("hello\nworld"));
        $this->assertSame(0, $protocol->input('hello'));
    }

    public function testPackCastsScalarToString(): void
    {
        $protocol = new TextProtocol();

        $this->assertSame("123\n", $protocol->pack(123));
        $this->assertSame('123', $protocol->unpack($protocol->pack(123)));
    }

    public function testUnpackRemovesOnlyOneEof(): void
    {
        $protocol = new TextProtocol();

        $this->assertSame("hello\n", $protocol->unpack("hello\n\n"));
        $this->assertSame('hello', $protocol->unpack('hello'));
    }

    public function testMultiCharacterEof(): void
    {
        $protocol = new TextProtocol();
        $protocol->setEof("\r\n");

        $packed = $protocol->pack('hello');

        $this->assertSame("hello\r\n", $packed);
        $this->assertSame(7, $protocol->input($packed . 'next'));
        $this->assertSame('hello', $protocol->unpack($packed));
    }

    public function testMultiCharacterEofWithProtocolHandler(): void
    {
        $protocol = new TextProtocol();
        $protocol->setEof("\r\n");
        $handler = new ProtocolHandler($protocol);
        $received = [];

        $handler->handle("first\r\nsecond\r\nincom", static function ($data) use (&$received) {
            $received[] = $data;
        });

        $this->assertSame(['first', 'second'], $received);
    }

    public function testCustomEof(): void
    {
        $protocol = new TextProtocol();
        $protocol->setEof('|');

        $this->assertSame('hello|', $protocol->pack('hello'));
        $this->assertSame(6, $protocol->input('hello|world'));
        $this->assertSame('hello', $protocol->unpack('hello|'));
    }

    public function testEmptyEofIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('EOF cannot be empty.');

        (new TextProtocol())->setEof('');
    }
}
