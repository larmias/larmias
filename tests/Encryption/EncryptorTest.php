<?php

declare(strict_types=1);

namespace LarmiasTest\Encryption;

use InvalidArgumentException;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Encryption\EncryptorInterface;
use Larmias\Encryption\Driver\OpenSSL;
use Larmias\Encryption\Encryptor;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class EncryptorTest extends TestCase
{
    public function testDriverIsResolvedFromConfigAndCached(): void
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('get')->willReturnCallback(static function (?string $key, mixed $default = null) {
            return match ($key) {
                'encryption' => ['default' => 'aes'],
                'encryption.default' => 'aes',
                'encryption.handlers.aes' => ['driver' => OpenSSL::class, 'key' => 'secret'],
                'encryption.handlers.aes.key' => 'secret',
                default => $default,
            };
        });

        $driver = $this->createMock(EncryptorInterface::class);
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->once())
            ->method('make')
            ->with(OpenSSL::class, ['config' => ['driver' => OpenSSL::class, 'key' => 'secret']])
            ->willReturn($driver);

        $encryptor = new Encryptor($container, $config);

        $this->assertSame($driver, $encryptor->driver());
        $this->assertSame($driver, $encryptor->driver());
        $this->assertSame(['default' => 'aes'], $encryptor->getConfig());
        $this->assertSame('secret', $encryptor->getConfig('handlers.aes.key', 'fallback'));
    }

    public function testDelegatesToDriver(): void
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('get')->willReturnCallback(static function (?string $key, mixed $default = null) {
            return match ($key) {
                'encryption.default' => 'aes',
                'encryption.handlers.aes' => ['driver' => OpenSSL::class],
                default => $default,
            };
        });

        $driver = $this->createMock(EncryptorInterface::class);
        $driver->method('encrypt')->with('plain', ['iv' => 'fixed'])->willReturn('encrypted');
        $driver->method('decrypt')->with('encrypted', ['iv' => 'fixed'])->willReturn('plain');
        $driver->method('generateKey')->with(16)->willReturn('generated');
        $driver->method('getKey')->willReturn('key');

        $container = $this->createMock(ContainerInterface::class);
        $container->method('make')->willReturn($driver);
        $encryptor = new Encryptor($container, $config);

        $this->assertSame('encrypted', $encryptor->encrypt('plain', ['iv' => 'fixed']));
        $this->assertSame('plain', $encryptor->decrypt('encrypted', ['iv' => 'fixed']));
        $this->assertSame('generated', $encryptor->generateKey(16));
        $this->assertSame('key', $encryptor->getKey());
    }

    public function testUnknownDriverThrows(): void
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('get')->willReturnCallback(static fn (?string $key, mixed $default = null) => $default);
        $container = $this->createMock(ContainerInterface::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Encryption driver [missing] is not configured.');

        (new Encryptor($container, $config))->driver('missing');
    }
}
