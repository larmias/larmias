<?php

declare(strict_types=1);

namespace LarmiasTest\JsonRpc;

use Larmias\Contracts\Protocol\ProtocolException;
use Larmias\JsonRpc\Protocol\FrameProtocol;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function pack;
use function strlen;

/**
 * @internal
 */
#[Group('unit')]
#[CoversNothing]
class FrameProtocolTest extends TestCase
{
    public function testPackUnpackRoundTrip(): void
    {
        $protocol = new FrameProtocol();
        $packed = $protocol->pack('{"a":1}');

        $this->assertSame(strlen($packed), $protocol->input($packed));
        $this->assertSame('{"a":1}', $protocol->unpack($packed));
    }

    public function testInputWaitsForFullHeader(): void
    {
        $protocol = new FrameProtocol();

        $this->assertSame(0, $protocol->input('abc'));
    }

    public function testInputReturnsDeclaredLengthWhenBodyIncomplete(): void
    {
        $protocol = new FrameProtocol();

        $this->assertSame(10, $protocol->input(pack('N', 10) . 'abc'));
    }

    public function testInputRejectsLengthSmallerThanHeader(): void
    {
        $protocol = new FrameProtocol();
        $malformed = pack('N', 2) . 'xy';

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Invalid frame length: 2');

        $protocol->input($malformed);
    }
}
