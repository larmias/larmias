<?php

declare(strict_types=1);

namespace LarmiasTest\Codec\Packer;

use Larmias\Codec\Packer\PhpSerializerPacker;
use Larmias\Contracts\PackerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class PhpSerializerPackerTest extends TestCase
{
    public function testImplementsPackerInterface(): void
    {
        $this->assertInstanceOf(PackerInterface::class, new PhpSerializerPacker());
    }

    public function testNumericTypesArePreserved(): void
    {
        $packer = new PhpSerializerPacker();

        $this->assertSame(123, $packer->unpack($packer->pack(123)));
        $this->assertSame(1.5, $packer->unpack($packer->pack(1.5)));
        $this->assertSame(1.0, $packer->unpack($packer->pack(1.0)));
        $this->assertSame('123', $packer->unpack($packer->pack('123')));
        $this->assertSame('1e3', $packer->unpack($packer->pack('1e3')));
        $this->assertSame(0, $packer->unpack($packer->pack(0)));
        $this->assertSame(-4.25, $packer->unpack($packer->pack(-4.25)));
    }

    public function testReadsLegacyNumericBytesWithoutConversion(): void
    {
        $packer = new PhpSerializerPacker();
        foreach (['123', '00123', '9223372036854775808', '1e3'] as $stored) {
            $this->assertSame($stored, $packer->unpack($stored));
        }
    }

    public function testRoundTripOtherTypes(): void
    {
        $packer = new PhpSerializerPacker();
        $object = new stdClass();
        $object->name = 'larmias';

        $this->assertSame('hello', $packer->unpack($packer->pack('hello')));
        $this->assertTrue($packer->unpack($packer->pack(true)));
        $this->assertFalse($packer->unpack($packer->pack(false)));
        $this->assertNull($packer->unpack($packer->pack(null)));
        $this->assertSame(['a' => 1, 'b' => [2, 3]], $packer->unpack($packer->pack(['a' => 1, 'b' => [2, 3]])));
        $this->assertEquals($object, $packer->unpack($packer->pack($object)));
    }

    public function testUnpackInvalidPayloadReturnsFalse(): void
    {
        $this->assertFalse(@(new PhpSerializerPacker())->unpack('not a serialized value'));
    }
}
