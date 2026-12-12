<?php

declare(strict_types=1);

namespace LarmiasTest\Cache;

use Larmias\Cache\CacheManager;
use Larmias\Cache\CacheTagHandler;
use Larmias\Contracts\CacheInterface;
use Larmias\Di\Container;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class CacheTagHandlerTest extends TestCase
{
    protected CacheManager $cacheManager;

    private CacheTagHandler $cacheTagHandler;

    private CacheInterface $cache;

    protected function setUp(): void
    {
        $this->cacheManager = Container::getInstance()->get(CacheManager::class);
        $this->cache = $this->cacheManager->get();
    }

    protected function tearDown(): void
    {
        $this->cache->clear();
    }

    public function testSet(): void
    {
        $key = 'test_key1';
        $value = 'test_value';
        $ttl = 3600;
        $result = $this->newCacheTag()->set($key, $value, $ttl);
        $this->assertTrue($result);
    }

    public function testRemember(): void
    {
        $key = 'test_key2';
        $value = 'computed_value';
        $ttl = 3600;

        $result = $this->newCacheTag()->remember($key, $value, $ttl);
        $this->assertEquals($value, $result);
    }

    public function testItemsWithSingleTag(): void
    {
        $tag = 'single_tag';
        $members = ['key1', 'key2', 'key3'];
        $cacheHandler = $this->newCacheTag([$tag]);
        $cacheHandler->set('key1', '1');
        $cacheHandler->set('key2', '1');
        $cacheHandler->set('key3', '1');

        $result = $cacheHandler->items($tag);

        $this->assertEquals($members, $result);
    }

    public function testItemsWithMultipleTags(): void
    {
        $tags = ['tag1', 'tag2'];
        $members1 = ['key1', 'key2'];
        $members2 = ['key3', 'key4'];
        $cacheHandler = $this->newCacheTag(['tag1']);
        $cacheHandler->set('key1', '1');
        $cacheHandler->set('key2', '1');
        $cacheHandler = $this->newCacheTag(['tag2']);
        $cacheHandler->set('key3', '1');
        $cacheHandler->set('key4', '1');

        $result = $this->newCacheTag($tags)->items($tags);

        $expected = [
            'tag1' => $members1,
            'tag2' => $members2,
        ];
        $this->assertEquals($expected, $result);
    }

    public function testClear(): void
    {
        $result = $this->newCacheTag()->clear();
        $this->assertTrue($result);
    }

    protected function newCacheTag(array $tags = ['tagDefault']): CacheTagHandler
    {
        return new CacheTagHandler($tags, $this->cache, $this->cache->driver());
    }
}
