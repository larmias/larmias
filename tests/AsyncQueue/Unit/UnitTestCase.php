<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Unit;

use Larmias\AsyncQueue\Driver\Redis;
use Larmias\AsyncQueue\Driver\RedisStream;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Larmias\Di\Container;
use LarmiasTest\AsyncQueue\Stub\FakeRedis;
use LarmiasTest\AsyncQueue\Stub\FakeStreamRedis;
use LarmiasTest\AsyncQueue\Stub\StubRedisFactory;
use PHPUnit\Framework\TestCase;

abstract class UnitTestCase extends TestCase
{
    protected const REDIS_CONFIG = [
        'redis_name' => 'default',
        'prefix' => 'queues:',
        'name' => 'default',
        'handle_timeout' => 10,
        'timeout' => 1,
        'timespan' => 0,
    ];

    protected const STREAM_CONFIG = [
        'redis_name' => 'default',
        'prefix' => 'queues:',
        'name' => 'default',
        'timeout' => 1,
        'timespan' => 0,
        'maxlength' => 0,
        'approximate' => false,
        'group' => 'streamGroup',
        'consumer' => 'streamConsumer',
        'fal_consumer' => 'streamFailConsumer',
    ];

    protected function container(): Container
    {
        return new Container();
    }

    protected function context(): ContextInterface
    {
        $context = $this->createMock(ContextInterface::class);
        $context->method('inCoroutine')->willReturn(false);
        $context->method('inFiber')->willReturn(false);
        return $context;
    }

    protected function makeRedis(FakeRedis $redis, array $config = []): Redis
    {
        $container = $this->container();
        $container->bind(RedisFactoryInterface::class, new StubRedisFactory($redis));

        return new Redis($container, $this->context(), null, null, array_merge(self::REDIS_CONFIG, $config));
    }

    protected function makeStream(FakeStreamRedis $redis, array $config = []): RedisStream
    {
        $container = $this->container();
        $container->bind(RedisFactoryInterface::class, new StubRedisFactory($redis));

        return new RedisStream($container, $this->context(), null, null, array_merge(self::STREAM_CONFIG, $config));
    }
}
