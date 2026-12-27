<?php

declare(strict_types=1);

namespace LarmiasTest\Redis;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Larmias\Pool\Pool;
use Larmias\Redis\Providers\RedisServiceProvider;
use Larmias\Redis\RedisFactory;
use Larmias\Redis\RedisProxy;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

use function array_filter;
use function array_map;
use function bin2hex;
use function count;
use function getenv;
use function hash;
use function is_array;
use function is_int;
use function microtime;
use function random_bytes;
use function random_int;
use function range;
use function sprintf;
use function uniqid;
use function usleep;
use function var_export;

#[Group('integration')]
/**
 * Swoole 协程下多协程共用连接池时的读写一致性：普通命令、管道、大值回复、切库、订阅、心跳都不得串数据。
 * 子协程里的断言异常不会回传给 PHPUnit，统一先收集失败信息，再在主协程里断言。
 * @internal
 * @coversNothing
 */
class RedisCoroutineConsistencyTest extends TestCase
{
    private const KEY_PREFIX = 'larmias:cc:';

    private RedisFactoryInterface $factory;

    protected function setUp(): void
    {
        $this->requireEngine('swoole');
        $this->requireExtension('redis');

        $container = $this->container();
        (new RedisServiceProvider($container))->register();
        $container->bind(RedisFactoryInterface::class, RedisFactory::class);
        $this->factory = $container->get(RedisFactoryInterface::class);
    }

    /**
     * 多协程并发读写：每条协程读回的必须是自己的值，事务结果数组只能来自本协程，连接不泄漏。
     */
    public function testConcurrentCoroutinesNeverMixCommands(): void
    {
        foreach ([1, 2, 10] as $maxActive) {
            $proxy = $this->createProxy(['min_active' => 1, 'max_active' => $maxActive]);
            $failures = [];

            $this->runInCoroutine(function () use ($proxy, $maxActive, &$failures): void {
                $this->flushKeys($proxy, self::KEY_PREFIX . 'mix:*');
                $proxy->del(self::KEY_PREFIX . 'mix:counter', self::KEY_PREFIX . 'mix:tx-counter', self::KEY_PREFIX . 'mix:list');

                $workers = 16;
                $iterations = 20;
                $done = new Channel($workers);
                for ($worker = 0; $worker < $workers; ++$worker) {
                    Coroutine::create(function () use ($worker, $iterations, $proxy, $done, &$failures): void {
                        try {
                            for ($i = 0; $i < $iterations; ++$i) {
                                $tag = sprintf('%d-%d-%s', $worker, $i, bin2hex(random_bytes(4)));
                                $key = self::KEY_PREFIX . "mix:a:{$worker}:{$i}";
                                $proxy->set($key, $tag);
                                usleep(random_int(0, 800));
                                $actual = $proxy->get($key);
                                if ($actual !== $tag) {
                                    $failures[] = sprintf('read mismatch on %s: %s', $key, var_export($actual, true));
                                }
                                $counter = $proxy->incr(self::KEY_PREFIX . 'mix:counter');
                                if (! is_int($counter) || $counter < 1) {
                                    $failures[] = 'incr returned ' . var_export($counter, true);
                                }

                                $txKey = self::KEY_PREFIX . "mix:t:{$worker}:{$i}";
                                $proxy->multi();
                                $proxy->set($txKey, $tag);
                                $proxy->rPush(self::KEY_PREFIX . 'mix:list', (string) $worker);
                                $proxy->incr(self::KEY_PREFIX . 'mix:tx-counter');
                                $result = $proxy->exec();
                                if (! is_array($result) || count($result) !== 3 || $result[0] !== true || ! is_int($result[1]) || ! is_int($result[2])) {
                                    $failures[] = sprintf('transaction mismatch on %s: %s', $txKey, var_export($result, true));
                                }
                                if ($proxy->get($txKey) !== $tag) {
                                    $failures[] = "committed value mismatch on {$txKey}";
                                }
                            }
                        } catch (Throwable $e) {
                            $failures[] = sprintf('worker %d threw %s: %s', $worker, $e::class, $e->getMessage());
                        } finally {
                            $done->push(true);
                        }
                    });
                }
                for ($i = 0; $i < $workers; ++$i) {
                    $done->pop(30.0);
                }

                $this->assertSame([], $failures);
                $total = $workers * $iterations;
                $this->assertSame($total, (int) $proxy->get(self::KEY_PREFIX . 'mix:counter'));
                $this->assertSame($total, (int) $proxy->get(self::KEY_PREFIX . 'mix:tx-counter'));
                $this->assertSame($total, $proxy->lLen(self::KEY_PREFIX . 'mix:list'));

                $pool = $this->poolOf($proxy);
                $this->assertLessThanOrEqual($maxActive, $pool->getConnectionCount(), '连接数不得超过 max_active');
                $this->assertSame($pool->getConnectionCount(), $pool->getIdleCount(), '所有连接都应归还');

                $this->flushKeys($proxy, self::KEY_PREFIX . 'mix:*');
                $proxy->del(self::KEY_PREFIX . 'mix:list');
            });
        }
    }

    /**
     * 大值回复会跨多个 TCP 包、读取过程中多次让出：并发下不得读到别人的内容，长管道的结果顺序不得错位。
     */
    public function testConcurrentLargeRepliesAndLongPipelinesStayIntact(): void
    {
        $proxy = $this->createProxy(['max_active' => 4]);
        $failures = [];

        $this->runInCoroutine(function () use ($proxy, &$failures): void {
            $this->flushKeys($proxy, self::KEY_PREFIX . 'bulk:*');

            $workers = 6;
            $iterations = 3;
            $size = 262144;
            $pipelineSize = 300;
            $done = new Channel($workers);
            for ($worker = 0; $worker < $workers; ++$worker) {
                Coroutine::create(function () use ($worker, $iterations, $size, $pipelineSize, $proxy, $done, &$failures): void {
                    try {
                        for ($i = 0; $i < $iterations; ++$i) {
                            $payload = "{$worker}:{$i}:" . random_bytes($size);
                            $digest = hash('sha256', $payload);
                            $key = self::KEY_PREFIX . "bulk:{$worker}";
                            $tag = "{$worker}-{$i}";
                            $proxy->set($key, $payload);
                            $proxy->set($key . ':small', $tag);
                            usleep(random_int(0, 1500));
                            if (hash('sha256', (string) $proxy->get($key)) !== $digest) {
                                $failures[] = "large value mismatch on {$key}";
                            }

                            $proxy->pipeline();
                            for ($n = 0; $n < $pipelineSize; ++$n) {
                                $proxy->rPush($key . ':list', "{$tag}-{$n}");
                                $proxy->get($key . ':small');
                            }
                            $result = $proxy->exec();
                            if (! is_array($result) || count($result) !== $pipelineSize * 2) {
                                $failures[] = 'pipeline length mismatch: ' . count($result ?: []);
                            } else {
                                for ($n = 0; $n < $pipelineSize; ++$n) {
                                    if ($result[$n * 2] !== $n + 1 || $result[$n * 2 + 1] !== $tag) {
                                        $failures[] = "pipeline reply mismatch at {$n} on {$key}";
                                        break;
                                    }
                                }
                            }
                            $proxy->del($key . ':list');
                        }
                    } catch (Throwable $e) {
                        $failures[] = sprintf('worker %d threw %s: %s', $worker, $e::class, $e->getMessage());
                    } finally {
                        $done->push(true);
                    }
                });
            }
            for ($i = 0; $i < $workers; ++$i) {
                $done->pop(60.0);
            }

            $this->assertSame([], $failures);
            $this->flushKeys($proxy, self::KEY_PREFIX . 'bulk:*');
        });
    }

    /**
     * 并发管道：结果数组只能来自本协程；按文档写法用 pipeline() 返回的原生对象收尾后，代理的下一条命令恢复正常语义。
     */
    public function testConcurrentPipelinesReturnTheirOwnResults(): void
    {
        $proxy = $this->createProxy(['max_active' => 3]);
        $failures = [];

        $this->runInCoroutine(function () use ($proxy, &$failures): void {
            $this->flushKeys($proxy, self::KEY_PREFIX . 'pipe:*');
            $proxy->del(self::KEY_PREFIX . 'pipe:list');

            $workers = 10;
            $iterations = 15;
            $done = new Channel($workers);
            for ($worker = 0; $worker < $workers; ++$worker) {
                Coroutine::create(function () use ($worker, $iterations, $proxy, $done, &$failures): void {
                    try {
                        for ($i = 0; $i < $iterations; ++$i) {
                            $tag = "{$worker}-{$i}";

                            $proxy->pipeline();
                            $proxy->set(self::KEY_PREFIX . "pipe:a:{$worker}", $tag);
                            $proxy->get(self::KEY_PREFIX . "pipe:a:{$worker}");
                            $proxy->rPush(self::KEY_PREFIX . 'pipe:list', $tag);
                            $result = $proxy->exec();
                            if (! is_array($result) || count($result) !== 3 || $result[0] !== true || $result[1] !== $tag || ! is_int($result[2])) {
                                $failures[] = 'pipeline mismatch: ' . var_export($result, true);
                            }

                            $pipe = $proxy->pipeline();
                            $pipe->set(self::KEY_PREFIX . "pipe:b:{$worker}", $tag);
                            $pipe->get(self::KEY_PREFIX . "pipe:b:{$worker}");
                            $result = $pipe->exec();
                            if (! is_array($result) || $result !== [true, $tag]) {
                                $failures[] = 'raw pipeline mismatch: ' . var_export($result, true);
                            }
                            if ($proxy->get(self::KEY_PREFIX . "pipe:b:{$worker}") !== $tag) {
                                $failures[] = 'command after raw pipeline returned wrong value';
                            }
                        }
                    } catch (Throwable $e) {
                        $failures[] = sprintf('worker %d threw %s: %s', $worker, $e::class, $e->getMessage());
                    } finally {
                        $done->push(true);
                    }
                });
            }
            for ($i = 0; $i < $workers; ++$i) {
                $done->pop(30.0);
            }

            $this->assertSame([], $failures);
            $this->assertSame($workers * $iterations, $proxy->lLen(self::KEY_PREFIX . 'pipe:list'));
            $this->flushKeys($proxy, self::KEY_PREFIX . 'pipe:*');
            $proxy->del(self::KEY_PREFIX . 'pipe:list');
        });
    }

    /**
     * 切库会话按协程隔离：切库协程只读写目标库，结束后回到配置库；其他协程始终在配置库。
     */
    public function testSelectDatabaseSessionIsIsolatedBetweenCoroutines(): void
    {
        foreach ([1, 4] as $maxActive) {
            $proxy = $this->createProxy(['min_active' => 1, 'max_active' => $maxActive]);
            $failures = [];

            $this->runInCoroutine(function () use ($proxy, &$failures): void {
                for ($db = 0; $db <= 5; ++$db) {
                    $proxy->select($db);
                    $this->flushKeys($proxy, self::KEY_PREFIX . 'db:*');
                }
                $proxy->select(0);

                $workers = 12;
                $iterations = 15;
                $done = new Channel($workers);
                for ($worker = 0; $worker < $workers; ++$worker) {
                    Coroutine::create(function () use ($worker, $iterations, $proxy, $done, &$failures): void {
                        $switching = $worker % 2 === 0;
                        $db = (int) ($worker / 2) % 5 + 1;
                        $value = $switching ? "db{$db}" : 'db0';
                        try {
                            for ($i = 0; $i < $iterations; ++$i) {
                                if ($switching) {
                                    $proxy->select($db);
                                }
                                $key = self::KEY_PREFIX . "db:{$worker}";
                                $proxy->set($key, $value);
                                usleep(random_int(0, 300));
                                $actual = $proxy->get($key);
                                if ($actual !== $value) {
                                    $failures[] = "worker {$worker} expected {$value} in iteration {$i}, got " . var_export($actual, true);
                                }
                                if ($switching) {
                                    $proxy->endSession();
                                    if ($proxy->getDatabase() !== 0) {
                                        $failures[] = "worker {$worker} not back to db 0 after endSession";
                                    }
                                    if ($proxy->get($key) !== false) {
                                        $failures[] = "worker {$worker} key visible in db 0";
                                    }
                                }
                            }
                        } catch (Throwable $e) {
                            $failures[] = sprintf('worker %d threw %s: %s', $worker, $e::class, $e->getMessage());
                        } finally {
                            $done->push(true);
                        }
                    });
                }
                for ($i = 0; $i < $workers; ++$i) {
                    $done->pop(30.0);
                }

                $this->assertSame([], $failures);
                for ($worker = 0; $worker < $workers; ++$worker) {
                    $expected = $worker % 2 === 0 ? false : 'db0';
                    $this->assertSame($expected, $proxy->get(self::KEY_PREFIX . "db:{$worker}"), "db 0 中 worker {$worker} 的键状态不符");
                }

                for ($db = 0; $db <= 5; ++$db) {
                    $proxy->select($db);
                    $this->flushKeys($proxy, self::KEY_PREFIX . 'db:*');
                }
                $proxy->select(0);
            });
        }
    }

    /**
     * 并发订阅：每个订阅者只收到自己频道的消息，顺序正确；订阅结束后池仍可用。
     */
    public function testConcurrentSubscribersOnlyReceiveTheirOwnMessages(): void
    {
        $proxy = $this->createProxy(['max_active' => 6]);
        $failures = [];

        $this->runInCoroutine(function () use ($proxy, &$failures): void {
            $subscribers = 3;
            $messages = 40;
            $done = new Channel($subscribers);
            for ($s = 0; $s < $subscribers; ++$s) {
                Coroutine::create(function () use ($s, $messages, $proxy, $done, &$failures): void {
                    $channel = self::KEY_PREFIX . "pubsub:{$s}";
                    $received = [];
                    try {
                        $proxy->subscribe([$channel], function ($redis, string $name, string $message) use ($s, $channel, $messages, &$received, &$failures): void {
                            if ($name !== $channel) {
                                $failures[] = "subscriber {$s} received message from {$name}";
                            }
                            $received[] = $message;
                            if (count($received) >= $messages) {
                                $redis->unsubscribe([$channel]);
                            }
                        });
                    } catch (Throwable $e) {
                        $failures[] = sprintf('subscriber %d threw %s: %s', $s, $e::class, $e->getMessage());
                    }
                    if ($received !== array_map(static fn (int $i): string => "{$s}-{$i}", range(0, $messages - 1))) {
                        $failures[] = "subscriber {$s} received " . count($received) . ' message(s), expected ' . $messages;
                    }
                    $done->push(true);
                });
            }
            $channels = [];
            for ($s = 0; $s < $subscribers; ++$s) {
                $channels[] = self::KEY_PREFIX . "pubsub:{$s}";
            }
            // 等全部订阅者在服务端就绪，再开始发布
            $deadline = microtime(true) + 5.0;
            do {
                $counts = $proxy->pubSub('numsub', $channels);
                $ready = is_array($counts) ? count(array_filter($counts, static fn ($count): bool => $count === 1)) : 0;
                if ($ready === $subscribers) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            $this->assertSame($subscribers, $ready, '订阅者应在超时前就绪');

            for ($i = 0; $i < $messages; ++$i) {
                for ($s = 0; $s < $subscribers; ++$s) {
                    $proxy->publish($channels[$s], "{$s}-{$i}");
                }
                usleep(1000);
            }
            for ($s = 0; $s < $subscribers; ++$s) {
                $done->pop(30.0);
            }

            $this->assertSame([], $failures);
            $this->assertTrue($proxy->ping());
        });
    }

    /**
     * 心跳定时器在并发事务期间清理空闲连接：不得影响进行中的事务，结束后所有连接归还。
     */
    public function testHeartbeatDoesNotDisturbConcurrentTransactions(): void
    {
        $failures = [];

        $this->runInCoroutine(function () use (&$failures): void {
            // 池与心跳定时器都在协程内创建、结束前在协程内关闭：嵌套调度器里有常驻定时器会无法退出
            $proxy = $this->createProxy(['min_active' => 1, 'max_active' => 4, 'heartbeat' => 0.05, 'max_idle_time' => 0.5, 'wait_timeout' => 3.0]);
            $pool = $this->poolOf($proxy);
            $counter = self::KEY_PREFIX . 'heartbeat:counter';

            try {
                $workers = 6;
                $iterations = 120;
                $done = new Channel($workers);
                for ($worker = 0; $worker < $workers; ++$worker) {
                    Coroutine::create(function () use ($worker, $iterations, $proxy, $counter, $done, &$failures): void {
                        try {
                            for ($i = 0; $i < $iterations; ++$i) {
                                $proxy->multi();
                                $proxy->incr($counter);
                                $proxy->set(self::KEY_PREFIX . "heartbeat:{$worker}", (string) $i);
                                $result = $proxy->exec();
                                if (! is_array($result) || count($result) !== 2 || ! is_int($result[0]) || $result[0] < 1 || $result[1] !== true) {
                                    $failures[] = 'transaction mismatch: ' . var_export($result, true);
                                }
                                if ($i % 20 === 0) {
                                    usleep(10000); // 让连接空闲一段时间，触发空闲回收
                                }
                            }
                        } catch (Throwable $e) {
                            $failures[] = sprintf('worker %d threw %s: %s', $worker, $e::class, $e->getMessage());
                        } finally {
                            $done->push(true);
                        }
                    });
                }
                for ($i = 0; $i < $workers; ++$i) {
                    $done->pop(30.0);
                }

                $this->assertSame([], $failures);
                $this->assertSame($workers * $iterations, (int) $proxy->get($counter));
                $this->assertSame($pool->getConnectionCount(), $pool->getIdleCount(), '所有连接都应归还');
                $this->assertLessThanOrEqual(4, $pool->getConnectionCount());
                $this->flushKeys($proxy, self::KEY_PREFIX . 'heartbeat:*');
            } finally {
                $pool->close();
                $this->assertSame(0, $pool->getConnectionCount());
            }
        });
    }

    /**
     * 阻塞命令独占其连接直到返回，其他协程的命令不受影响。
     */
    public function testBlockingCommandDoesNotBlockOtherCoroutines(): void
    {
        $proxy = $this->createProxy(['min_active' => 2, 'max_active' => 3]);
        $key = self::KEY_PREFIX . 'blocking:list';

        $this->runInCoroutine(function () use ($proxy, $key): void {
            $result = new Channel(1);
            Coroutine::create(function () use ($proxy, $key, $result): void {
                try {
                    $result->push($proxy->blPop([$key], 5.0));
                } catch (Throwable $e) {
                    $result->push($e->getMessage());
                }
            });
            usleep(50000);
            $this->assertTrue($proxy->ping(), '阻塞命令期间其他协程仍可执行命令');
            $this->assertSame(1, $proxy->rPush($key, 'payload'));
            $this->assertSame([$key, 'payload'], $result->pop(30.0));
            $proxy->del($key);
        });
    }

    /**
     * 清理匹配模式的键。
     */
    private function flushKeys(RedisProxy $proxy, string $pattern): void
    {
        $keys = $proxy->keys($pattern);
        if ($keys) {
            $proxy->del($keys);
        }
    }

    private function poolOf(RedisProxy $proxy): Pool
    {
        $property = new ReflectionProperty(RedisProxy::class, 'redisPool');
        $pool = $property->getValue($proxy);
        $this->assertInstanceOf(Pool::class, $pool);
        return $pool;
    }

    /**
     * 每个用例使用独立的连接名与连接池。
     * @param array<string, mixed> $pool
     */
    private function createProxy(array $pool = []): RedisProxy
    {
        $name = 'cc_' . uniqid();
        $this->container()->get(ConfigInterface::class)->set('redis.connections.' . $name, [
            'host' => getenv('REDIS_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('REDIS_PORT') ?: 6379),
            'auth' => null,
            'db' => 0,
            'timeout' => 1.0,
            'pool' => $pool + ['min_active' => 0, 'max_active' => 10, 'wait_timeout' => 3.0, 'heartbeat' => 0.0],
        ]);
        $proxy = $this->factory->get($name);
        $this->assertInstanceOf(RedisProxy::class, $proxy);
        return $proxy;
    }
}
