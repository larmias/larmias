<?php

declare(strict_types=1);

namespace LarmiasTest\Support\Encryption;

use Larmias\Support\Encryption\Hash;
use LarmiasTest\Support\TestCase;
use PHPUnit\Framework\Attributes\Group;
use ValueError;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class HashTest extends TestCase
{
    public function testMakeAndCheck(): void
    {
        $hash = Hash::make('secret');
        $value = $hash->get();

        $this->assertIsString($value);
        $this->assertNotSame('secret', $value);
        $this->assertTrue($hash->check($value));
        $this->assertFalse($hash->check('another secret'));
        $this->assertFalse(Hash::make('another secret')->check($value));
    }

    public function testMakeWithAlgorithmAndOptions(): void
    {
        $hash = Hash::make('secret', PASSWORD_BCRYPT, ['cost' => 4]);
        $value = $hash->get();

        $this->assertStringStartsWith('$2y$04$', $value);
        $this->assertTrue($hash->check($value));
        $this->assertSame(4, password_get_info($value)['options']['cost']);
    }

    public function testConstructor(): void
    {
        $hash = new Hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);

        $this->assertTrue($hash->check($hash->get()));
    }

    public function testInvalidAlgorithmThrows(): void
    {
        $this->expectException(ValueError::class);

        Hash::make('secret', 'unknown-algorithm')->get();
    }
}
