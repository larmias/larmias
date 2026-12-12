<?php

declare(strict_types=1);

namespace LarmiasTest\Redis;

use Larmias\Redis\Pool\RedisConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class RedisConnectionTest extends TestCase
{
    private array $defaultConfig = [
        'host' => '127.0.0.1',
        'port' => 6379,
        'auth' => null,
        'db' => 0,
        'timeout' => 0.0,
        'read_timeout' => 0.0,
        'options' => [],
    ];

    public function testConstruct()
    {
        $config = ['host' => 'localhost', 'port' => 6380];
        $connection = new RedisConnection($config);

        $this->assertInstanceOf(RedisConnection::class, $connection);
        $this->assertEquals('localhost', $connection->getConfig()['host']);
        $this->assertEquals(6380, $connection->getConfig()['port']);
    }

    public function testDefaultConfig()
    {
        $connection = new RedisConnection();
        $config = $connection->getConfig();

        $this->assertEquals($this->defaultConfig, $config);
    }

    public function testConnect()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $result = $connection->connect();

        $this->assertTrue($result);
        $this->assertTrue($connection->isConnected());
    }

    public function testConnectWithAuth()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'auth' => 'password',
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);

        // 测试认证失败的情况
        $this->expectException(RedisException::class);
        $connection->connect();
    }

    public function testConnectWithDatabase()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'db' => 1,
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $connection->connect();

        $this->assertEquals(1, $connection->getDatabase());
    }

    public function testConnectWithOptions()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'options' => [
                Redis::OPT_SERIALIZER => Redis::SERIALIZER_JSON,
                Redis::OPT_PREFIX => 'test:',
            ],
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $connection->connect();

        $this->assertTrue($connection->isConnected());
    }

    public function testReset()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'db' => 1,
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $connection->connect();

        // 模拟数据库切换
        $connection->setDatabase(2);

        $result = $connection->reset();
        $this->assertTrue($result);
        $this->assertEquals(1, $connection->getDatabase());
    }

    public function testResetNoChange()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'db' => 1,
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $connection->connect();

        $result = $connection->reset();
        $this->assertTrue($result);
    }

    public function testPing()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $connection->connect();

        $this->assertTrue($connection->ping());
    }

    public function testPingWhenDisconnected()
    {
        $connection = new RedisConnection();
        $this->assertFalse($connection->ping());
    }

    public function testIsConnected()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $connection->connect();

        $this->assertTrue($connection->isConnected());
    }

    public function testIsConnectedWhenNotConnected()
    {
        $connection = new RedisConnection();
        $this->assertFalse($connection->isConnected());
    }

    public function testReconnect()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $connection->connect();

        $result = $connection->reconnect();
        $this->assertTrue($result);
        $this->assertTrue($connection->isConnected());
    }

    public function testClose()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $connection->connect();

        $this->assertTrue($connection->isConnected());

        $result = $connection->close();
        $this->assertTrue($result);
        $this->assertFalse($connection->isConnected());
    }

    public function testGetRaw()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $connection->connect();

        $raw = $connection->getRaw();
        $this->assertInstanceOf(Redis::class, $raw);
    }

    public function testGetDatabase()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'db' => 2,
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $connection->connect();

        $this->assertEquals(2, $connection->getDatabase());
    }

    public function testSetDatabase()
    {
        $connection = new RedisConnection();
        $connection->setDatabase(3);

        $this->assertEquals(3, $connection->getDatabase());
    }

    public function testConfig()
    {
        $config = [
            'host' => 'test.host',
            'port' => 1234,
            'timeout' => 2.0,
        ];

        $connection = new RedisConnection($config);
        $retrievedConfig = $connection->getConfig();

        $this->assertEquals('test.host', $retrievedConfig['host']);
        $this->assertEquals(1234, $retrievedConfig['port']);
        $this->assertEquals(2.0, $retrievedConfig['timeout']);
    }

    public function testCallMagicMethod()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'timeout' => 1.0,
        ];

        $connection = new RedisConnection($config);
        $connection->connect();

        // 设置一个值
        $result = $connection->set('test_key', 'test_value');
        $this->assertTrue($result);

        // 获取该值
        $value = $connection->get('test_key');
        $this->assertEquals('test_value', $value);

        // 删除该键
        $result = $connection->del('test_key');
        $this->assertEquals(1, $result);
    }

    public function testCreateRedisConnectionFailure()
    {
        $config = [
            'host' => 'invalid.host',
            'port' => 9999,
            'timeout' => 0.1,
        ];

        $connection = new RedisConnection($config);

        $this->expectException(RedisException::class);
        $connection->connect();
    }

    public function testConnectionWithZeroTimeout()
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 6379,
            'timeout' => 0.0,
        ];

        $connection = new RedisConnection($config);
        $result = $connection->connect();

        $this->assertTrue($result);
        $this->assertTrue($connection->isConnected());
    }
}
