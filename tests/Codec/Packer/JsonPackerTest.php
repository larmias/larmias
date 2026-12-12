<?php

declare(strict_types=1);

namespace LarmiasTest\Codec\Packer;

use InvalidArgumentException;
use Larmias\Codec\Packer\JsonPacker;
use Larmias\Contracts\PackerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class JsonPackerTest extends TestCase
{
    public function testImplementsPackerInterface(): void
    {
        $this->assertInstanceOf(PackerInterface::class, new JsonPacker());
    }

    public function testRoundTrip(): void
    {
        $packer = new JsonPacker();

        $this->assertSame(['name' => '张三', 'age' => 18], $packer->unpack($packer->pack(['name' => '张三', 'age' => 18])));
        $this->assertSame(123, $packer->unpack($packer->pack(123)));
        $this->assertTrue($packer->unpack($packer->pack(true)));
        $this->assertNull($packer->unpack($packer->pack(null)));
    }

    public function testUnpackInvalidJsonThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new JsonPacker())->unpack('{invalid}');
    }
}
