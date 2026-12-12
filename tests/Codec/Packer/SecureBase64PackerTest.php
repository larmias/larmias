<?php

declare(strict_types=1);

namespace LarmiasTest\Codec\Packer;

use Larmias\Codec\Packer\SecureBase64Packer;
use Larmias\Contracts\PackerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SecureBase64PackerTest extends TestCase
{
    public function testImplementsPackerInterface(): void
    {
        $this->assertInstanceOf(PackerInterface::class, new SecureBase64Packer());
    }

    public function testRoundTrip(): void
    {
        $packer = new SecureBase64Packer();
        $binary = "\x00\xff\x80hello";

        $this->assertSame('hello', $packer->unpack($packer->pack('hello')));
        $this->assertSame($binary, $packer->unpack($packer->pack($binary)));
    }

    public function testPackDoesNotContainPadding(): void
    {
        $packed = (new SecureBase64Packer())->pack('hello');

        $this->assertStringNotContainsString('=', $packed);
        $this->assertStringNotContainsString('+', $packed);
        $this->assertStringNotContainsString('/', $packed);
    }
}
