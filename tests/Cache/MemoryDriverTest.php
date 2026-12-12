<?php

declare(strict_types=1);

namespace LarmiasTest\Cache;

use Larmias\Cache\Driver\Memory;
use Larmias\Cache\Exception\InvalidCacheKeyException;
use Larmias\Codec\Packer\PhpSerializerPacker;
use Larmias\Contracts\ContainerInterface;
use Larmias\Di\Container;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class MemoryDriverTest extends TestCase
{
    private Memory $driver;

    private ContainerInterface $container;

    protected function setUp(): void
    {
        $this->container = Container::getInstance();

        $config = [
            'prefix' => 'test_',
            'tag_prefix' => 'tag:',
            'packer' => PhpSerializerPacker::class,
            'expire' => 3600,
            'size' => 0,
        ];

        $this->driver = new Memory($this->container, $config);
    }

    public function testGetNonExistentKey(): void
    {
        $result = $this->driver->get('nonexistent_key');
        $this->assertNull($result);

        $result = $this->driver->get('nonexistent_key', 'default_value');
        $this->assertEquals('default_value', $result);
    }

    public function testSetAndGet(): void
    {
        $key = 'test_key';
        $value = 'test_value';
        $result = $this->driver->set($key, $value);
        $this->assertTrue($result);

        $result = $this->driver->get($key);
        $this->assertEquals($value, $result);
    }

    public function testSetWithTtl(): void
    {
        $key = 'test_key_ttl';
        $value = 'test_value_ttl';

        $result = $this->driver->set($key, $value, 1); // 1秒后过期
        $this->assertTrue($result);

        sleep(2); // 等待过期

        $result = $this->driver->get($key);
        $this->assertNull($result);
    }

    public function testHas(): void
    {
        $key = 'test_has_key';
        $value = 'test_has_value';
        $this->assertFalse($this->driver->has($key));

        $this->driver->set($key, $value);
        $this->assertTrue($this->driver->has($key));
    }

    public function testDelete(): void
    {
        $key = 'test_delete_key';
        $value = 'test_delete_value';

        $this->driver->set($key, $value);
        $this->assertTrue($this->driver->has($key));

        $result = $this->driver->delete($key);
        $this->assertTrue($result);

        $this->assertFalse($this->driver->has($key));
    }

    public function testRejectsInvalidCacheKey(): void
    {
        $this->expectException(InvalidCacheKeyException::class);

        $this->driver->set('bad/key', 'value');
    }

    public function testExpiredTtlDeletesExistingValue(): void
    {
        $key = 'expired_ttl_key';

        $this->driver->set($key, 'value');
        $this->assertTrue($this->driver->has($key));
        $this->assertTrue($this->driver->set($key, 'new_value', -1));
        $this->assertFalse($this->driver->has($key));
    }

    public function testClear(): void
    {
        $key1 = 'test_clear_key1';
        $key2 = 'test_clear_key2';
        $value = 'test_value';

        $this->driver->set($key1, $value);
        $this->driver->set($key2, $value);

        $this->assertTrue($this->driver->has($key1));
        $this->assertTrue($this->driver->has($key2));

        $result = $this->driver->clear();
        $this->assertTrue($result);

        $this->assertFalse($this->driver->has($key1));
        $this->assertFalse($this->driver->has($key2));
    }

    public function testIncrement(): void
    {
        $key = 'test_increment_key';

        // 初始值为0，递增1
        $result = $this->driver->increment($key, 1);
        $this->assertEquals(1, $result);

        // 递增5
        $result = $this->driver->increment($key, 5);
        $this->assertEquals(6, $result);
    }

    public function testIncrementWithExistingValue(): void
    {
        $key = 'test_increment_existing_key';

        // 先设置一个初始值
        $this->driver->set($key, 10);

        // 递增1
        $result = $this->driver->increment($key);
        $this->assertSame(11, $result);
        $this->assertSame(11, $this->driver->get($key));
        $this->assertSame(10, $this->driver->decrement($key));
        $this->assertSame(10, $this->driver->get($key));
    }

    public function testDecrement(): void
    {
        $key = 'test_decrement_key';

        // 初始值为0，递减1
        $result = $this->driver->decrement($key, 1);
        $this->assertEquals(-1, $result);

        // 递减5
        $result = $this->driver->decrement($key, 5);
        $this->assertEquals(-6, $result);
    }

    public function testDecrementWithExistingValue(): void
    {
        $key = 'test_decrement_existing_key';

        // 先设置一个初始值
        $this->driver->set($key, 10);

        // 递减1
        $result = $this->driver->decrement($key, 1);
        $this->assertEquals(9, $result);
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

    public function testGetConfig(): void
    {
        $result = $this->driver->getConfig('prefix');
        $this->assertEquals('test_', $result);

        $result = $this->driver->getConfig('expire');
        $this->assertEquals(3600, $result);

        $result = $this->driver->getConfig('nonexistent', 'default');
        $this->assertEquals('default', $result);
    }

    public function testGetMultiple(): void
    {
        $keys = ['key1', 'key2', 'key3'];
        $values = ['value1', 'value2', 'value3'];

        foreach ($keys as $index => $key) {
            $this->driver->set($key, $values[$index]);
        }

        $result = $this->driver->getMultiple($keys);
        $expected = [
            'key1' => 'value1',
            'key2' => 'value2',
            'key3' => 'value3',
        ];
        $this->assertEquals($expected, $result);
    }

    public function testGetMultipleWithDefault(): void
    {
        $keys = ['existing_key', 'non_existing_key'];
        $default = 'default_value';

        $this->driver->set('existing_key', 'existing_value');

        $result = $this->driver->getMultiple($keys, $default);
        $expected = [
            'existing_key' => 'existing_value',
            'non_existing_key' => 'default_value',
        ];
        $this->assertEquals($expected, $result);
    }

    public function testSetMultiple(): void
    {
        $values = [
            'key1' => 'value1',
            'key2' => 'value2',
            'key3' => 'value3',
        ];

        $result = $this->driver->setMultiple($values);
        $this->assertTrue($result);

        foreach ($values as $key => $value) {
            $this->assertEquals($value, $this->driver->get($key));
        }
    }

    public function testMultipleOperationsAcceptIterable(): void
    {
        $values = (function () {
            yield 'iterable_key_1' => 'value1';
            yield 'iterable_key_2' => 'value2';
        })();

        $this->assertTrue($this->driver->setMultiple($values));
        $this->assertSame([
            'iterable_key_1' => 'value1',
            'iterable_key_2' => 'value2',
        ], $this->driver->getMultiple((function () {
            yield 'iterable_key_1';
            yield 'iterable_key_2';
        })()));
        $this->assertTrue($this->driver->deleteMultiple((function () {
            yield 'iterable_key_1';
            yield 'iterable_key_2';
        })()));
    }

    public function testDeleteMultiple(): void
    {
        $keys = ['key1', 'key2', 'key3'];
        $values = ['value1', 'value2', 'value3'];

        foreach ($keys as $index => $key) {
            $this->driver->set($key, $values[$index]);
        }

        foreach ($keys as $key) {
            $this->assertTrue($this->driver->has($key));
        }

        $result = $this->driver->deleteMultiple($keys);
        $this->assertTrue($result);

        foreach ($keys as $key) {
            $this->assertFalse($this->driver->has($key));
        }
    }

    public function testSAdd(): void
    {
        $result = $this->driver->sAdd('test_collection', 'item1');
        $this->assertEquals(1, $result);

        $result = $this->driver->sAdd('test_collection', 'item2');
        $this->assertEquals(2, $result);

        $result = $this->driver->sAdd('test_collection', 'item1'); // 重复项
        $this->assertEquals(2, $result); // 数量不应增加

        $members = $this->driver->sMembers('test_collection');
        $this->assertCount(2, $members);
        $this->assertContains('item1', $members);
        $this->assertContains('item2', $members);
    }

    public function testSDel(): void
    {
        $this->driver->sAdd('test_collection', 'item1');
        $this->driver->sAdd('test_collection', 'item2');

        $members = $this->driver->sMembers('test_collection');
        $this->assertCount(2, $members);

        $result = $this->driver->sDel('test_collection');
        $this->assertTrue($result);

        $members = $this->driver->sMembers('test_collection');
        $this->assertCount(0, $members);
    }

    public function testSMembers(): void
    {
        $this->driver->sAdd('test_collection', 'item1');
        $this->driver->sAdd('test_collection', 'item2');

        $members = $this->driver->sMembers('test_collection');
        $this->assertCount(2, $members);
        $this->assertContains('item1', $members);
        $this->assertContains('item2', $members);
    }

    public function testSMembersEmpty(): void
    {
        $members = $this->driver->sMembers('nonexistent_collection');
        $this->assertEquals([], $members);
    }

    public function testRemember(): void
    {
        $key = 'remember_key';
        $value = 'computed_value';

        // 第一次调用，缓存不存在，应计算并缓存
        $result = $this->driver->remember($key, $value);
        $this->assertEquals($value, $result);

        // 第二次调用，应直接返回缓存值
        $result = $this->driver->remember($key, 'different_value');
        $this->assertEquals($value, $result); // 应该还是第一次的值
    }

    public function testRememberWithExistingValue(): void
    {
        $key = 'existing_remember_key';
        $existingValue = 'existing_value';

        // 先设置一个值
        $this->driver->set($key, $existingValue);

        // 使用remember，应该返回已存在的值而不是计算新值
        $result = $this->driver->remember($key, 'computed_value');
        $this->assertEquals($existingValue, $result);
    }

    public function testGetHandler(): void
    {
        $handler = $this->driver->getHandler();
        $this->assertNull($handler);
    }
}
