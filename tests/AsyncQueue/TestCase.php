<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue;

use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\AsyncQueue\Providers\QueueServiceProvider;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Di\Container;
use Larmias\Redis\Providers\RedisServiceProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected QueueInterface $queue;
    protected ConnectionInterface $redis;
    protected string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $redis = require __DIR__ . '/../App/config/redis.php';
        if ($port = getenv('LARMIAS_QUEUE_REDIS_PORT')) {
            $redis['connections']['default']['host'] = '127.0.0.1';
            $redis['connections']['default']['port'] = (int)$port;
            $redis['connections']['default']['auth'] = null;
            $redis['connections']['default']['db'] = 0;
        }
        $connection = $redis['connections']['default'];
        $socket = @fsockopen($connection['host'], $connection['port'], $errno, $error, 1);
        if ($socket === false) {
            if ($port) {
                self::fail("Test Redis connection failed ($errno): $error");
            }
            $this->markTestSkipped("Redis connection unavailable ($errno): $error");
        }
        fclose($socket);

        $queues = require __DIR__ . '/../App/config/async_queue.php';
        $prefix = 'queue-test:' . bin2hex(random_bytes(12)) . ':';
        $queues['default'] = 'redis';
        $queues['queues']['redis']['prefix'] = $prefix;
        $queues['queues']['redisStream']['prefix'] = $prefix;
        $this->key = $prefix . 'default';
        $redis['connections']['default']['pool']['heartbeat'] = 0;

        $container = new Container();
        $container->bind([
            ConfigInterface::class => new Config(['redis' => $redis, 'async_queue' => $queues]),
            ContextInterface::class => $this->createStub(ContextInterface::class),
            CoroutineInterface::class => $this->createStub(CoroutineInterface::class),
            ChannelFactoryInterface::class => $this->createStub(ChannelFactoryInterface::class),
            TimerInterface::class => $this->createStub(TimerInterface::class),
        ]);
        (new RedisServiceProvider($container))->register();
        (new QueueServiceProvider($container))->register();
        $this->redis = $container->get(RedisFactoryInterface::class)->get();
        self::assertTrue((bool)$this->redis->ping());
        $this->queue = $container->get(QueueInterface::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            $keys = [$this->key];
            foreach (['waiting', 'processing', 'delayed', 'reserved', 'timeout', 'failed', 'stream-delay:streamGroup'] as $type) {
                $keys[] = $this->key . ':' . $type;
            }
            $this->redis->del($keys);
            $this->redis->close();
        }
        parent::tearDown();
    }
}
