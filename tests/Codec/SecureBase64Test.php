<?php

declare(strict_types=1);

namespace LarmiasTest\Codec;

use Larmias\Codec\SecureBase64;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SecureBase64Test extends TestCase
{
    public function testEncodeAndDecode(): void
    {
        $this->assertSame('hello', SecureBase64::decode(SecureBase64::encode('hello')));
        $this->assertSame('123', SecureBase64::decode(SecureBase64::encode(123)));
        $this->assertSame('hi', SecureBase64::decode(SecureBase64::encode('hi')));
        $this->assertSame('hey', SecureBase64::decode(SecureBase64::encode('hey')));
    }

    public function testEncodeUsesUrlSafeCharactersWithoutPadding(): void
    {
        $binary = "\xfb\xff\xfe";
        $encoded = SecureBase64::encode($binary);

        $this->assertStringNotContainsString('+', $encoded);
        $this->assertStringNotContainsString('/', $encoded);
        $this->assertStringNotContainsString('=', $encoded);
        $this->assertSame('-_', substr($encoded, 0, 2));
        $this->assertSame($binary, SecureBase64::decode($encoded));
    }

    public function testDecodeAcceptsPaddedInput(): void
    {
        $this->assertSame('hello', SecureBase64::decode('aGVsbG8='));
        $this->assertSame('hi', SecureBase64::decode('aGk='));
        $this->assertSame('hey', SecureBase64::decode('aGV5'));
    }

    public function testDecodeInvalidLengthReturnsFalse(): void
    {
        $this->assertFalse(SecureBase64::decode('A'));
        $this->assertFalse(SecureBase64::decode('abcde'));
    }

    public function testBinaryRoundTrip(): void
    {
        $binary = random_bytes(64);

        $this->assertSame($binary, SecureBase64::decode(SecureBase64::encode($binary)));
    }
}
