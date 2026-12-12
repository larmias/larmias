<?php

declare(strict_types=1);

namespace LarmiasTest\Cache;

use Larmias\Cache\Driver\Redis;
use Larmias\Di\Container;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class RedisDriverTest extends TestCase
{
    private Redis $driver;

    protected function setUp(): void
    {
        $this->driver = new Redis(Container::getInstance(), ['prefix' => 'test_']);
    }

    public function testGetNonExistentKey(): void
    {
        $key = 'nonexistent_key';
        $result = $this->driver->get($key);
        $this->assertNull($result);

        $result = $this->driver->get($key, 'default_value');
        $this->assertEquals('default_value', $result);
    }

    public function testGetExistingKey(): void
    {
        $key = 'test_key';
        $unpackedValue = 'test_value';
        $this->driver->set($key, $unpackedValue);
        $result = $this->driver->get($key);
        $this->assertEquals($unpackedValue, $result);
    }

    public function testSet(): void
    {
        $key = 'test_key';
        $value = 'test_value';
        $result = $this->driver->set($key, $value);
        $this->assertTrue($result);
    }

    public function testSetWithTtl(): void
    {
        $key = 'test_key';
        $value = 'test_value';
        $ttl = 3600;
        $result = $this->driver->set($key, $value, $ttl);
        $this->assertTrue($result);
    }

    public function testDelete(): void
    {
        $key = 'test_key';
        $result = $this->driver->delete($key);
        $this->assertTrue($result);
    }

    public function testDeleteNonExistent(): void
    {
        $key = 'nonexistent_key';
        $result = $this->driver->delete($key);
        $this->assertFalse($result);
    }

    public function testClear(): void
    {
        $result = $this->driver->clear();
        $this->assertTrue($result);
    }

    public function testHas(): void
    {
        $key = 'test_key';
        $result = $this->driver->has($key);
        $this->assertFalse($result);
    }

    public function testHasNonExistent(): void
    {
        $key = 'nonexistent_key';
        $prefixedKey = 'test_' . $key;
        $result = $this->driver->has($key);
        $this->assertFalse($result);
    }

    public function testIncrement(): void
    {
        $key = 'test_increment_key';
        $step = 5;
        $result = $this->driver->increment($key, $step);
        $this->assertEquals(5, $result);
    }

    public function testSetAndReadCounter(): void
    {
        $key = 'counter_roundtrip';
        try {
            $this->driver->set($key, 10, 60);
            $this->assertSame(11, $this->driver->increment($key));
            $this->assertSame('11', $this->driver->get($key));
            $this->assertSame(10, $this->driver->decrement($key));
            $this->assertSame('10', $this->driver->get($key));
        } finally {
            $this->driver->delete($key);
        }
    }

    public function testIncrementDefaultStep(): void
    {
        $key = 'test_increment_default_key';
        $result = $this->driver->increment($key); // 使用默认步长
        $this->assertEquals(1, $result);
    }

    public function testDecrement(): void
    {
        $key = 'test_decrement_key';
        $step = 3;
        $result = $this->driver->decrement($key, $step);
        $this->assertEquals(-3, $result);
    }

    public function testDecrementDefaultStep(): void
    {
        $key = 'test_decrement_default_key';
        $result = $this->driver->decrement($key); // 使用默认步长
        $this->assertEquals(-1, $result);
    }

    public function testSAdd(): void
    {
        $key = 'test_collection';
        $value = 'test_item';
        $result = $this->driver->sAdd($key, $value);
        $this->assertEquals(1, $result);
    }

    public function testSDel(): void
    {
        $key = 'test_collection';
        $result = $this->driver->sDel($key);
        $this->assertTrue($result);
    }

    public function testSMembers(): void
    {
        $key = 'test_collection';
        $this->driver->sAdd($key, 'item1');
        $this->driver->sAdd($key, 'item2');
        $this->driver->sAdd($key, 'item3');
        $this->driver->sAdd($key, 'item1');
        $members = ['item1', 'item2', 'item3'];
        $result = $this->driver->sMembers($key);
        $this->driver->sDel($key);
        $this->assertEquals($members, $result);
    }

    public function testGetCacheKey(): void
    {
        $key = 'test_key';
        $expected = 'test_' . $key;

        $result = $this->driver->getCacheKey($key);
        $this->assertEquals($expected, $result);
    }

    public function testGetTagKey(): void
    {
        $key = 'test_tag';
        $expected = 'tag:' . $key;

        $result = $this->driver->getTagKey($key);
        $this->assertEquals($expected, $result);
    }
}
