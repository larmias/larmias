<?php

declare(strict_types=1);

namespace LarmiasTest\Cache;

use InvalidArgumentException;
use Larmias\Cache\Driver\File;
use Larmias\Cache\Exception\CacheException;
use Larmias\Cache\Exception\InvalidCacheKeyException;
use Larmias\Contracts\ContainerInterface;
use Larmias\Di\Container;
use Larmias\Support\FileSystem;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function sys_get_temp_dir;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class FileDriverTest extends TestCase
{
    private File $driver;

    private ContainerInterface $container;

    private string $cacheDir;

    protected function setUp(): void
    {
        $this->container = Container::getInstance();
        $this->cacheDir = sys_get_temp_dir() . '/larmias_cache_test_' . uniqid();
        if (! is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0755, true);
        }

        $config = [
            'path' => $this->cacheDir,
            'prefix' => 'test_',
            'cache_sub_dir' => true,
            'hash_type' => 'md5',
            'expire' => 3600,
        ];

        $this->driver = new File($this->container, $config);
    }

    protected function tearDown(): void
    {
        $fileSystem = new FileSystem();
        $fileSystem->deleteDirectory($this->cacheDir, true);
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

    public function testDecrement(): void
    {
        $key = 'test_decrement_key';

        // 设置初始值为10
        $this->driver->set($key, 10);

        // 递减1
        $result = $this->driver->decrement($key, 1);
        $this->assertEquals(9, $result);

        // 递减5
        $result = $this->driver->decrement($key, 5);
        $this->assertEquals(4, $result);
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

    public function testGetCacheKey(): void
    {
        $key = 'test_key';
        $hashedKey = hash('md5', $key);
        $expected = $this->cacheDir . DIRECTORY_SEPARATOR . rawurlencode('test_') . DIRECTORY_SEPARATOR . substr($hashedKey, 0, 2) . DIRECTORY_SEPARATOR . $hashedKey;

        $result = $this->driver->getCacheKey($key);
        $this->assertEquals($expected, $result);
    }

    public function testGetCacheKeyWithoutSubDir(): void
    {
        $config = [
            'path' => $this->cacheDir,
            'prefix' => 'test_',
            'cache_sub_dir' => false,
            'hash_type' => 'md5',
            'expire' => 3600,
        ];

        $driver = new File($this->container, $config);

        $key = 'test_key';
        $hashedKey = hash('md5', $key);
        $expected = $this->cacheDir . DIRECTORY_SEPARATOR . rawurlencode('test_') . DIRECTORY_SEPARATOR . $hashedKey;

        $result = $driver->getCacheKey($key);
        $this->assertEquals($expected, $result);
    }

    public function testGetCacheKeyWithoutPrefix(): void
    {
        $config = [
            'path' => $this->cacheDir,
            'prefix' => '',
            'cache_sub_dir' => false,
            'hash_type' => 'md5',
            'expire' => 3600,
        ];

        $driver = new File($this->container, $config);

        $key = 'test_key';
        $hashedKey = hash('md5', $key);
        $expected = $this->cacheDir . DIRECTORY_SEPARATOR . $hashedKey;

        $result = $driver->getCacheKey($key);
        $this->assertEquals($expected, $result);
    }

    public function testGetCacheKeyWithoutHash(): void
    {
        $config = [
            'path' => $this->cacheDir,
            'prefix' => '',
            'cache_sub_dir' => false,
            'hash_type' => '',
            'expire' => 3600,
        ];

        $driver = new File($this->container, $config);

        $key = 'test_key';
        $expected = $this->cacheDir . DIRECTORY_SEPARATOR . rawurlencode($key);

        $result = $driver->getCacheKey($key);
        $this->assertEquals($expected, $result);
    }

    public function testGetCacheKeyWithoutHashEncodesUnsafeFilenameCharacters(): void
    {
        $config = [
            'path' => $this->cacheDir,
            'prefix' => '',
            'cache_sub_dir' => false,
            'hash_type' => '',
            'expire' => 3600,
        ];

        $driver = new File($this->container, $config);

        $key = 'tenant:key';
        $this->assertSame($this->cacheDir . DIRECTORY_SEPARATOR . rawurlencode($key), $driver->getCacheKey($key));
        $this->assertTrue($driver->set($key, 'value'));
        $this->assertSame('value', $driver->get($key));
    }

    public function testPrefixIsEncodedAsSafeDirectoryName(): void
    {
        $config = [
            'path' => $this->cacheDir,
            'prefix' => 'tenant:one',
            'cache_sub_dir' => false,
            'hash_type' => '',
            'expire' => 3600,
        ];

        $driver = new File($this->container, $config);

        $this->assertSame(
            $this->cacheDir . DIRECTORY_SEPARATOR . rawurlencode('tenant:one') . DIRECTORY_SEPARATOR . rawurlencode('key'),
            $driver->getCacheKey('key')
        );
    }

    public function testUnsupportedHashAlgorithmIsRejected(): void
    {
        $driver = new File($this->container, [
            'path' => $this->cacheDir,
            'prefix' => '',
            'cache_sub_dir' => false,
            'hash_type' => 'unsupported-hash',
            'expire' => 3600,
        ]);

        $this->expectException(InvalidArgumentException::class);

        $driver->getCacheKey('key');
    }

    public function testRejectsInvalidCacheKey(): void
    {
        $this->expectException(InvalidCacheKeyException::class);

        $this->driver->set('../outside', 'value');
    }

    public function testExpiredTtlDeletesExistingValue(): void
    {
        $key = 'expired_ttl_key';

        $this->driver->set($key, 'value');
        $this->assertTrue($this->driver->has($key));
        $this->assertTrue($this->driver->set($key, 'new_value', -1));
        $this->assertFalse($this->driver->has($key));
    }

    public function testCorruptedCacheFileIsDeletedAndReturnsDefault(): void
    {
        $key = 'corrupted_key';
        $this->driver->set($key, 'value');
        $file = $this->driver->getCacheKey($key);
        file_put_contents($file, 'not serialized cache');

        $this->assertSame('default', $this->driver->get($key, 'default'));
        $this->assertFileDoesNotExist($file);
    }

    public function testExpiredCache(): void
    {
        $key = 'test_expired_key';
        $value = 'test_expired_value';

        // 设置1秒后过期的缓存
        $this->driver->set($key, $value, 1);

        sleep(2); // 等待过期

        $result = $this->driver->get($key);
        $this->assertNull($result);

        $result = $this->driver->has($key);
        $this->assertFalse($result);
    }

    public function testGetMultiple(): void
    {
        $keys = ['key1', 'key2', 'key3'];
        $expected = [
            'key1' => 'value1',
            'key2' => 'value2',
            'key3' => 'value3',
        ];

        // Mock get 方法的行为
        $this->driver->set('key1', 'value1');
        $this->driver->set('key2', 'value2');
        $this->driver->set('key3', 'value3');

        $result = $this->driver->getMultiple($keys);
        $this->assertEquals($expected, $result);
    }

    public function testGetMultipleWithDefault(): void
    {
        $keys = ['existing_key', 'non_existing_key'];
        $default = 'default_value';
        $expected = [
            'existing_key' => 'existing_value',
            'non_existing_key' => 'default_value',
        ];

        $this->driver->set('existing_key', 'existing_value');
        $this->driver->set('non_existing_key', 'default_value');

        $result = $this->driver->getMultiple($keys, $default);
        $this->assertEquals($expected, $result);
    }

    public function testGetMultipleWithInvalidKeys(): void
    {
        $this->expectException(InvalidCacheKeyException::class);
        $this->driver->getMultiple('invalid_keys');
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

        // 验证每个键值对都被设置了
        foreach ($values as $key => $value) {
            $this->assertTrue($this->driver->has($key));
        }
    }

    public function testSetMultipleWithInvalidValues(): void
    {
        $this->expectException(InvalidCacheKeyException::class);
        $this->driver->setMultiple('invalid_values');
    }

    public function testSetMultipleAcceptsIterableAndValidatesKeys(): void
    {
        $values = (function () {
            yield 'iterable_key_1' => 'value1';
            yield 'iterable_key_2' => 'value2';
        })();

        $this->assertTrue($this->driver->setMultiple($values));
        $this->assertSame([
            'iterable_key_1' => 'value1',
            'iterable_key_2' => 'value2',
        ], $this->driver->getMultiple(['iterable_key_1', 'iterable_key_2']));
    }

    public function testDeleteMultiple(): void
    {
        $keys = ['key1', 'key2', 'key3'];

        $result = $this->driver->deleteMultiple($keys);
        $this->assertTrue($result);

        // 验证每个键都被删除了
        foreach ($keys as $key) {
            $this->assertFalse($this->driver->has($key));
        }
    }

    public function testDeleteMultipleWithInvalidKeys(): void
    {
        $this->expectException(InvalidCacheKeyException::class);
        $this->driver->deleteMultiple('invalid_keys');
    }

    public function testSAdd(): void
    {
        // 准备初始数组
        $initialItems = ['item1', 'item2'];
        $this->driver->set('tag:test_tag', $initialItems);

        $result = $this->driver->sAdd('test_tag', 'item3');
        $this->assertEquals(3, $result); // 原始2个元素加上新增的1个

        // 验证新数组包含所有元素
        $expectedArray = ['item1', 'item2', 'item3'];
        $this->assertEquals($this->driver->get('tag:test_tag'), $expectedArray);
    }

    public function testSAddWithDuplicate(): void
    {
        // 准备初始数组，包含重复项
        $initialItems = ['item1', 'item2'];
        $this->driver->set('tag:test_duplicate', $initialItems);

        // 添加已存在的元素
        $result = $this->driver->sAdd('test_duplicate', 'item1');
        $this->assertEquals(2, $result); // 数量不应增加

        // 验证数组仍然去重
        $expectedArray = ['item1', 'item2']; // item1重复，所以不会添加
        $this->assertEquals($this->driver->get('tag:test_duplicate'), $expectedArray);
    }

    public function testSAddWithNonArray(): void
    {
        $this->driver->set('tag:test_non_array', 'not_an_array');

        $this->expectException(CacheException::class);
        $this->expectExceptionMessage('Only array cache can be pushed.');
        $this->driver->sAdd('test_non_array', 'item');
    }

    public function testSDel(): void
    {
        $result = $this->driver->sDel('test_tag');
        $this->assertTrue($result);

        // 验证删除的是带标签前缀的键
        $this->assertTrue($this->driver->delete('tag:test_tag'));
    }

    public function testSMembers(): void
    {
        $expectedMembers = ['member1', 'member2', 'member3'];
        $this->driver->set('tag:test_members', $expectedMembers);

        $result = $this->driver->sMembers('test_members');
        $this->assertEquals($expectedMembers, $result);
    }

    public function testSMembersWithEmpty(): void
    {
        $this->driver->set('tag:test_empty', null);

        $result = $this->driver->sMembers('test_empty');
        $this->assertEquals([], $result);
    }

    public function testRemember(): void
    {
        $computedValue = 'computed_value';
        $result = $this->driver->remember('remember_key', $computedValue);
        $this->assertEquals($computedValue, $result);

        $this->driver->remember('remember_key', 'test123');

        // 验证值被设置到了缓存
        $this->assertEquals($this->driver->get('remember_key'), $computedValue);
    }

    public function testRememberWithExistingValue(): void
    {
        // 缓存已存在，应直接返回缓存值
        $cachedValue = 'cached_value';
        $this->driver->set('existing_key', $cachedValue);

        $result = $this->driver->remember('existing_key', 'should_not_be_used');
        $this->assertEquals($cachedValue, $result);

        // 验证 set 没有被调用
        $this->assertNotEquals($this->driver->get('existing_key'), 'should_not_be_used');
    }

    public function testGetTagKey(): void
    {
        $key = 'test_tag';
        $expected = 'tag:' . $key;

        $result = $this->driver->getTagKey($key);
        $this->assertEquals($expected, $result);
    }
}
