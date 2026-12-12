<?php

declare(strict_types=1);

namespace LarmiasTest\Encryption;

use Larmias\Codec\Packer\SecureBase64Packer;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Encryption\EncryptException;
use Larmias\Encryption\Driver\OpenSSL;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use const OPENSSL_RAW_DATA;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class OpenSSLTest extends TestCase
{
    private OpenSSL $driver;

    private ContainerInterface $container;

    protected function setUp(): void
    {
        $this->container = $this->createMock(ContainerInterface::class);
        $config = [
            'key' => 'test_key_32_bytes_long_for_aes_256',
            'cipher' => 'aes-256-cbc',
            'digest' => 'SHA256',
        ];
        $this->driver = new OpenSSL($this->container, $config);
    }

    public function testEncrypt(): void
    {
        $data = 'test_data_to_encrypt';
        $encrypted = $this->driver->encrypt($data);

        $this->assertIsString($encrypted);
        $this->assertNotEmpty($encrypted);
        $this->assertNotEquals($data, $encrypted);
    }

    public function testEncryptWithParams(): void
    {
        $data = 'test_data_with_params';
        $key = 'another_test_key_32_bytes_long_key';
        $params = [
            'key' => $key,
            'cipher' => 'aes-128-cbc',
        ];

        $encrypted = $this->driver->encrypt($data, $params);

        $this->assertIsString($encrypted);
        $this->assertNotEmpty($encrypted);
        $this->assertNotEquals($data, $encrypted);
    }

    public function testEncryptWithoutKey(): void
    {
        $config = [
            'key' => null,
        ];
        $driver = new OpenSSL($this->container, $config);

        $this->expectException(EncryptException::class);
        $driver->encrypt('test_data');
    }

    public function testDecrypt(): void
    {
        $data = 'test_data_to_decrypt';
        $encrypted = $this->driver->encrypt($data);
        $decrypted = $this->driver->decrypt($encrypted);

        $this->assertEquals($data, $decrypted);
    }

    public function testDecryptWithParams(): void
    {
        $data = 'test_data_to_decrypt_with_params';
        $key = 'another_test_key_32_bytes_long_key';
        $params = [
            'key' => $key,
            'cipher' => 'aes-128-cbc',
        ];

        $encrypted = $this->driver->encrypt($data, $params);
        $decrypted = $this->driver->decrypt($encrypted, $params);

        $this->assertEquals($data, $decrypted);
    }

    public function testDecryptWithoutKey(): void
    {
        $config = [
            'key' => null,
        ];
        $driver = new OpenSSL($this->container, $config);

        $this->expectException(EncryptException::class);
        $driver->decrypt('encrypted_data');
    }

    public function testDecryptWithInvalidData(): void
    {
        $this->expectException(EncryptException::class);
        $this->driver->decrypt('invalid_encrypted_data');
    }

    public function testDecryptWithTamperedData(): void
    {
        $data = 'test_data_for_tampering';
        $encrypted = $this->driver->encrypt($data);

        // 修改加密数据以模拟篡改
        $encrypted[-1] = $encrypted[-1] ^ "\x01";

        $this->expectException(EncryptException::class);
        $this->driver->decrypt($encrypted);
    }

    public function testGenerateKey(): void
    {
        $key = $this->driver->generateKey();
        $this->assertIsString($key);
        $this->assertEquals(32, strlen($key)); // 默认使用aes-256-cbc，密钥长度为32字节

        $customKey = $this->driver->generateKey(16);
        $this->assertIsString($customKey);
        $this->assertEquals(16, strlen($customKey));
    }

    public function testGetKey(): void
    {
        $key = $this->driver->getKey();
        $this->assertEquals('test_key_32_bytes_long_for_aes_256', $key);
    }

    public function testSupportedCiphers(): void
    {
        $reflection = new ReflectionClass(OpenSSL::class);
        $supportedCiphersProperty = $reflection->getProperty('supportedCiphers');
        $supportedCiphersProperty->setAccessible(true);
        $supportedCiphers = $supportedCiphersProperty->getValue();

        $this->assertIsArray($supportedCiphers);
        $this->assertArrayHasKey('aes-128-cbc', $supportedCiphers);
        $this->assertArrayHasKey('aes-256-cbc', $supportedCiphers);
        $this->assertArrayHasKey('aes-128-gcm', $supportedCiphers);
        $this->assertArrayHasKey('aes-256-gcm', $supportedCiphers);

        $this->assertEquals(16, $supportedCiphers['aes-128-cbc']['size']);
        $this->assertEquals(32, $supportedCiphers['aes-256-cbc']['size']);
        $this->assertEquals(16, $supportedCiphers['aes-128-gcm']['size']);
        $this->assertEquals(32, $supportedCiphers['aes-256-gcm']['size']);
    }

    public function testConfigDefaults(): void
    {
        $config = [
            'key' => 'test_key',
        ];
        $driver = new OpenSSL($this->container, $config);

        $reflection = new ReflectionClass($driver);
        $configProperty = $reflection->getProperty('config');
        $configProperty->setAccessible(true);
        $actualConfig = $configProperty->getValue($driver);

        $this->assertEquals('aes-128-cbc', $actualConfig['cipher']);
        $this->assertEquals(OPENSSL_RAW_DATA, $actualConfig['options']);
        $this->assertEquals('SHA512', $actualConfig['digest']);
    }

    public function testSubstr(): void
    {
        $str = 'hello world';

        $result = $this->callProtectedMethod('substr', [$str, 0, 5]);
        $this->assertEquals('hello', $result);

        $result = $this->callProtectedMethod('substr', [$str, 6]);
        $this->assertEquals('world', $result);

        $result = $this->callProtectedMethod('substr', [$str, -5]);
        $this->assertEquals('world', $result);
    }

    public function testAeadCiphersRoundTrip(): void
    {
        foreach (['aes-128-gcm', 'aes-256-gcm'] as $cipher) {
            $driver = new OpenSSL($this->container, [
                'key' => str_repeat('k', 32),
                'cipher' => $cipher,
            ]);

            $encrypted = $driver->encrypt('secret message');
            $this->assertNotSame('secret message', $encrypted);
            $this->assertSame('secret message', $driver->decrypt($encrypted));
        }
    }

    public function testAeadTamperedDataIsRejected(): void
    {
        $driver = new OpenSSL($this->container, [
            'key' => str_repeat('k', 32),
            'cipher' => 'aes-128-gcm',
        ]);
        $encrypted = $driver->encrypt('secret message', ['iv' => pack('N3', 0, 0, 276)]);
        $this->assertSame('secret message', $driver->decrypt($encrypted));
        $encrypted[-1] = $encrypted[-1] ^ "\x01";

        $this->expectException(EncryptException::class);
        $driver->decrypt($encrypted);
    }

    public function testNonShaDigestRoundTrip(): void
    {
        $driver = new OpenSSL($this->container, ['key' => 'key', 'digest' => 'md5']);

        $this->assertSame('secret', $driver->decrypt($driver->encrypt('secret')));
    }

    public function testFixedIvProducesDeterministicCiphertext(): void
    {
        $params = ['iv' => str_repeat('i', 16)];
        $first = $this->driver->encrypt('same', $params);
        $second = $this->driver->encrypt('same', $params);

        $this->assertSame($first, $second);
        $this->assertSame('same', $this->driver->decrypt($first, $params));
    }

    public function testGenerateKeyForSupportedCiphers(): void
    {
        $sizes = [];
        foreach (['aes-128-cbc' => 16, 'aes-256-cbc' => 32, 'aes-128-gcm' => 16, 'aes-256-gcm' => 32] as $cipher => $size) {
            $driver = new OpenSSL($this->container, ['key' => 'key', 'cipher' => $cipher]);
            $sizes[$cipher] = strlen($driver->generateKey());
        }

        $this->assertSame([16, 32, 16, 32], array_values($sizes));
    }

    public function testPackerIntegration(): void
    {
        $packer = new SecureBase64Packer();
        $container = $this->createMock(ContainerInterface::class);
        $container->method('make')->willReturn($packer);
        $driver = new OpenSSL($container, [
            'key' => str_repeat('k', 32),
            'cipher' => 'aes-256-cbc',
            'packer' => SecureBase64Packer::class,
        ]);

        $encrypted = $driver->encrypt('packed');
        $this->assertStringNotContainsString('=', $encrypted);
        $this->assertSame('packed', $driver->decrypt($encrypted));
    }

    private function callProtectedMethod(string $methodName, array $params = [])
    {
        $reflection = new ReflectionClass($this->driver);
        $method = $reflection->getMethod($methodName);
        $method->setAccessible(true);
        return $method->invokeArgs($this->driver, $params);
    }
}
