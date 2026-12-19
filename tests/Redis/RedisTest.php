<?php

declare(strict_types=1);

namespace LarmiasTest\Redis;

use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class RedisTest extends TestCase
{
    public function testConnect(): void
    {
        $redis = $this->getRedis();
        $this->assertTrue($redis->ping());
        $redis->set('larmias_connect_key', uniqid());
        $this->assertTrue($redis->exists('larmias_connect_key') > 0);
    }

    public function testStr(): void
    {
        $redis = $this->getRedis();
        $key = 'larmias_redis_1';
        $key2 = 'larmias_redis_2';
        $value = uniqid();
        $this->assertTrue($redis->set($key, $value));
        $this->assertFalse($redis->setnx($key, $value));
        $this->assertSame($value, $redis->get($key));
        $this->assertTrue($redis->del($key) > 0);
        $redis->setex($key2, 1, $value);
        $this->assertSame($value, $redis->get($key2));
        usleep(1100000);
        $this->assertFalse($redis->exists($key2) > 0);
    }

    public function testTrans(): void
    {
        $redis = $this->getRedis();
        $key1 = 'larmias_redis_1';
        $key2 = 'larmias_redis_2';
        $value1 = uniqid();
        $value2 = uniqid();
        $redis->multi();
        $redis->set($key1, $value1);
        $redis->set($key2, $value2);
        $this->assertIsArray($redis->exec());
        $this->assertSame($value1, $redis->get($key1));
        $this->assertSame($value2, $redis->get($key2));
        $redis->del($key1, $key2);
    }

    public function testSet(): void
    {
        $key = 'larmias_set';
        $redis = $this->getRedis();
        $redis->del($key);
        $redis->sAdd($key, 1);
        $redis->sAdd($key, 2);
        $redis->sAdd($key, 3);
        $this->assertSame($redis->sCard($key), 3);
        $list = $redis->sMembers($key);
        $this->assertSame($list, ['1', '2', '3']);
        $this->assertTrue($redis->sRem($key, 1) > 0);
        $this->assertTrue($redis->sRem($key, 2) > 0);
        $this->assertTrue($redis->sRem($key, 3) > 0);
        $this->assertSame($redis->sCard($key), 0);
        $this->assertTrue(true);
    }
}
