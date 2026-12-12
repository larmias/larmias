<?php

declare(strict_types=1);

namespace LarmiasTest\Cache;

use Larmias\Contracts\Cache\CacheTagHandlerInterface;
use Larmias\Contracts\CacheInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\SimpleCache\InvalidArgumentException;
use Throwable;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class CacheTest extends TestCase
{
    /**
     * @throws InvalidArgumentException|Throwable
     */
    public function testFileDriver(): void
    {
        $this->testDriver($this->getFileDriver());
    }

    /**
     * @throws InvalidArgumentException|Throwable
     */
    public function testRedisDriver(): void
    {
        $this->testDriver($this->getRedisDriver());
    }

    /**
     * @throws InvalidArgumentException
     */
    protected function testDriver(CacheInterface $cache): void
    {
        $key = 'larmias_cache_1';
        $value = uniqid();
        $this->assertTrue($cache->set($key, $value));
        $this->assertSame($cache->get($key), $value);
        $this->assertTrue($cache->has($key));
        $this->assertTrue($cache->delete($key));
        $this->assertFalse($cache->has($key));

        $this->assertTrue($cache->set($key, $value, 1));
        $this->assertSame($cache->get($key), $value);
        sleep(2);
        $this->assertFalse($cache->has($key));

        $multiple = ['larmias_cache_1' => uniqid(), 'larmias_cache_2' => uniqid()];
        $this->assertTrue($cache->setMultiple($multiple, 1));
        $this->assertSame($cache->getMultiple(array_keys($multiple)), $multiple);
        $this->assertTrue($cache->deleteMultiple(array_keys($multiple)));

        $key2 = 'larmias_cache_2';
        $cache->increment($key2);
        $cache->increment($key2);

        $this->assertEquals(2, $cache->get($key2));
        $cache->decrement($key2);
        $cache->decrement($key2);
        $this->assertEquals(0, $cache->get($key2));

        $key3 = 'larmias_cache_3';
        $cache->remember($key3, 'test1');
        $this->assertEquals('test1', $cache->get($key3));
        $cache->remember($key3, 'test2');
        $this->assertEquals('test1', $cache->get($key3));

        /** @var CacheTagHandlerInterface $tagHandler */
        $tagHandler = $cache->tag('tag');
        $tagHandler->set('larmias_tag_1', 'test123');
        $tagHandler->remember('larmias_tag_2', 'test123');
        $this->assertEquals('test123', $cache->get('larmias_tag_2'));
        $tagHandler->remember('larmias_tag_2', 'test666');
        $this->assertEquals('test123', $cache->get('larmias_tag_2'));

        $this->assertEquals(['larmias_tag_1', 'larmias_tag_2'], $tagHandler->items('tag'));
        $this->assertTrue($tagHandler->clear());

        $this->assertTrue($cache->clear());
    }
}
