<?php

declare(strict_types=1);

namespace LarmiasTest\Redis;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Pool\PoolException;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Larmias\Redis\Providers\RedisServiceProvider;
use Larmias\Redis\RedisFactory;
use Larmias\Redis\RedisProxy;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use stdClass;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

use function count;
use function getenv;
use function is_array;
use function is_int;
use function random_int;
use function spl_object_id;
use function sprintf;
use function uniqid;
use function usleep;
use function var_export;

#[Group('integration')]
/**
 * Swoole 协程下的事务语义：会话连接按协程隔离，提交/回滚互不干扰，未收尾的事务不会泄漏给下一位借用者。
 * 子协程里的断言异常不会回传给 PHPUnit，统一先收集失败信息，再在主协程里断言。
 * @internal
 * @coversNothing
 */
class RedisCoroutineTransactionTest extends TestCase
{
    private const KEY_PREFIX = 'larmias:tx:';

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
     * 多协程各自开启事务：discard() 不得生效，exec() 的结果只能包含本协程排入的命令。
     */
    public function testCommitAndRollbackAreIsolatedPerCoroutine(): void
    {
        foreach ([1, 4] as $maxActive) {
            $proxy = $this->createProxy(['max_active' => $maxActive]);
            $failures = [];

            $this->runInCoroutine(function () use ($proxy, &$failures): void {
                $this->flushKeys($proxy, self::KEY_PREFIX . 'commit:*');
                $proxy->del(self::KEY_PREFIX . 'commit-counter', self::KEY_PREFIX . 'rollback-counter');

                $workers = 12;
                $iterations = 15;
                $ready = new Channel($workers);
                $start = new Channel($workers);
                $done = new Channel($workers);
                for ($worker = 0; $worker < $workers; ++$worker) {
                    Coroutine::create(function () use ($worker, $iterations, $proxy, $ready, $start, $done, &$failures): void {
                        $key = self::KEY_PREFIX . "commit:{$worker}";
                        $proxy->set($key, 'init');
                        $committed = 'init';
                        $ready->push(true);
                        $start->pop(30.0);
                        try {
                            for ($i = 0; $i < $iterations; ++$i) {
                                usleep(random_int(0, 500));
                                $proxy->multi();
                                $proxy->set($key, "rollback-{$i}");
                                $proxy->incr(self::KEY_PREFIX . 'rollback-counter');
                                $proxy->discard();
                                $actual = $proxy->get($key);
                                if ($actual !== $committed) {
                                    $failures[] = sprintf('rollback leaked: worker %d got %s', $worker, var_export($actual, true));
                                }

                                usleep(random_int(0, 500));
                                $proxy->multi();
                                $proxy->set($key, "commit-{$i}");
                                $proxy->incr(self::KEY_PREFIX . 'commit-counter');
                                $result = $proxy->exec();
                                $committed = "commit-{$i}";
                                if (! is_array($result) || count($result) !== 2 || $result[0] !== true || ! is_int($result[1]) || $result[1] < 1) {
                                    $failures[] = sprintf('exec mismatch: worker %d iteration %d got %s', $worker, $i, var_export($result, true));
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
                    $ready->pop(30.0);
                }
                for ($i = 0; $i < $workers; ++$i) {
                    $start->push(true);
                }
                for ($i = 0; $i < $workers; ++$i) {
                    $done->pop(30.0);
                }

                $this->assertSame([], $failures);
                $this->assertFalse($proxy->get(self::KEY_PREFIX . 'rollback-counter'), '回滚的命令不得生效');
                $this->assertSame($workers * $iterations, (int) $proxy->get(self::KEY_PREFIX . 'commit-counter'));
                for ($worker = 0; $worker < $workers; ++$worker) {
                    $this->assertSame(sprintf('commit-%d', $iterations - 1), $proxy->get(self::KEY_PREFIX . "commit:{$worker}"));
                }
                $this->flushKeys($proxy, self::KEY_PREFIX . 'commit:*');
                $proxy->del(self::KEY_PREFIX . 'commit-counter', self::KEY_PREFIX . 'rollback-counter');
            });
        }
    }

    /**
     * WATCH 的键在提交前被其他客户端修改：exec() 返回 false，之后的连接仍可正常开启事务。
     */
    public function testWatchedTransactionAbortReturnsFalse(): void
    {
        $proxy = $this->createProxy(['max_active' => 2]);
        $rival = $this->createProxy(['max_active' => 1]);
        $key = self::KEY_PREFIX . 'watch';

        $this->runInCoroutine(function () use ($proxy, $rival, $key): void {
            $proxy->set($key, '10');
            $proxy->watch($key);
            $proxy->multi();
            $proxy->decrBy($key, 100);
            $rival->set($key, '20');
            $this->assertFalse($proxy->exec(), 'WATCH 的键被修改后 exec 应返回 false');
            $this->assertSame('20', $proxy->get($key));

            $proxy->watch($key);
            $proxy->multi();
            $proxy->incr($key);
            $this->assertSame([21], $proxy->exec());
            $this->assertSame('21', $proxy->get($key));
            $proxy->del($key);
        });
    }

    /**
     * 高竞争下用 WATCH + 重试做累加：被打断的 exec 返回 false，重试后不得丢失更新。
     */
    public function testWatchRetryUnderContentionKeepsCounterExact(): void
    {
        $proxy = $this->createProxy(['max_active' => 4]);
        $key = self::KEY_PREFIX . 'balance';
        $aborted = 0;
        $failures = [];

        $this->runInCoroutine(function () use ($proxy, $key, &$aborted, &$failures): void {
            $proxy->set($key, '0');
            $workers = 10;
            $iterations = 20;
            $done = new Channel($workers);
            for ($worker = 0; $worker < $workers; ++$worker) {
                Coroutine::create(function () use ($worker, $iterations, $proxy, $key, $done, &$aborted, &$failures): void {
                    try {
                        for ($i = 0; $i < $iterations; ++$i) {
                            $attempts = 0;
                            do {
                                ++$attempts;
                                $proxy->watch($key);
                                $value = (int) $proxy->get($key);
                                usleep(random_int(0, 300));
                                $proxy->multi();
                                $proxy->set($key, (string) ($value + 1));
                                $result = $proxy->exec();
                                if ($result === false) {
                                    ++$aborted;
                                } elseif ($result !== [true]) {
                                    $failures[] = sprintf('worker %d got %s', $worker, var_export($result, true));
                                }
                            } while ($result === false && $attempts < 500);
                            if ($result === false) {
                                $failures[] = "worker {$worker} kept aborting";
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
            $this->assertSame((string) ($workers * $iterations), $proxy->get($key), 'WATCH 重试不得丢失更新');
            $proxy->del($key);
        });
    }

    /**
     * 子协程拿到的是另一条连接：看不到父协程未提交的写入，它的写入也不会被父事务的 discard() 回滚。
     */
    public function testChildCoroutineRunsOutsideParentTransaction(): void
    {
        $proxy = $this->createProxy(['min_active' => 2, 'max_active' => 4]);

        $this->runInCoroutine(function () use ($proxy): void {
            $parentKey = self::KEY_PREFIX . 'child:parent';
            $queuedKey = self::KEY_PREFIX . 'child:queued';
            $childKey = self::KEY_PREFIX . 'child:child';
            $proxy->set($parentKey, 'old');

            $proxy->multi();
            $proxy->set($parentKey, 'new');
            $proxy->set($queuedKey, 'queued');

            $seen = new Channel(1);
            Coroutine::create(function () use ($proxy, $parentKey, $queuedKey, $childKey, $seen): void {
                $snapshot = [$proxy->get($parentKey), $proxy->get($queuedKey)];
                $proxy->set($childKey, 'by-child');
                $seen->push($snapshot);
            });
            $this->assertSame(['old', false], $seen->pop(30.0));
            $this->assertTrue($proxy->discard());

            $this->assertSame('old', $proxy->get($parentKey));
            $this->assertFalse($proxy->get($queuedKey));
            $this->assertSame('by-child', $proxy->get($childKey));
            $proxy->del($parentKey, $childKey);
        });
    }

    /**
     * 协程在事务未提交时结束：连接归还后，下一位借用者拿到的必须是已 DISCARD 的连接。
     */
    public function testAbandonedTransactionIsDiscardedBeforeReuse(): void
    {
        $proxy = $this->createProxy(['min_active' => 1, 'max_active' => 1]);
        $key = self::KEY_PREFIX . 'abandoned';

        $this->runInCoroutine(function () use ($proxy, $key): void {
            $holder = new stdClass();
            Coroutine::create(function () use ($proxy, $key, $holder): void {
                $proxy->multi();
                $proxy->set($key, 'never-committed');
                $holder->id = spl_object_id($proxy->getConnection(true));
                // 不 exec/discard，直接结束协程
            });

            // max_active=1：这里会一直等到持有者协程结束、连接归还
            $connection = $proxy->getConnection();
            $this->assertSame($holder->id, spl_object_id($connection), '应复用持有者归还的同一条连接');
            $connection->release();

            $this->assertFalse($proxy->get($key), '未提交的命令不得被执行');
            $this->assertFalse($proxy->exec(), '不应残留事务状态');
            $proxy->set($key, 'fresh');
            $this->assertSame('fresh', $proxy->get($key));
            $proxy->del($key);
        });
    }

    /**
     * 持有未提交事务的协程归还连接时，正在排队等连接的协程拿到的也是干净连接。
     */
    public function testWaiterReceivesCleanConnectionAfterOpenTransactionEnds(): void
    {
        $proxy = $this->createProxy(['min_active' => 1, 'max_active' => 1]);
        $key = self::KEY_PREFIX . 'waiter';

        $this->runInCoroutine(function () use ($proxy, $key): void {
            $holding = new Channel(1);
            Coroutine::create(function () use ($proxy, $key, $holding): void {
                $proxy->multi();
                $proxy->set($key, 'holder');
                $holding->push(true);
                usleep(50000);
            });
            $this->assertTrue($holding->pop(30.0));

            $waiterResult = new Channel(1);
            Coroutine::create(function () use ($proxy, $key, $waiterResult): void {
                try {
                    $waiterResult->push([$proxy->get($key), $proxy->set($key . ':written', '1')]);
                } catch (Throwable $e) {
                    $waiterResult->push($e->getMessage());
                }
            });
            $this->assertSame([false, true], $waiterResult->pop(30.0), '排队者不应读到或执行持有者未提交的命令');
            $this->assertFalse($proxy->get($key));
            $proxy->del($key, $key . ':written');
        });
    }

    /**
     * endSession()/close() 提前结束会话：已入队的命令被丢弃，之后的命令回到普通模式。
     */
    public function testEndingSessionMidTransactionDropsQueuedCommands(): void
    {
        $proxy = $this->createProxy(['min_active' => 1, 'max_active' => 1]);
        $key = self::KEY_PREFIX . 'session';

        $this->runInCoroutine(function () use ($proxy, $key): void {
            $proxy->multi();
            $proxy->set($key, 'A');
            $proxy->endSession();
            $this->assertFalse($proxy->get($key));
            $this->assertFalse($proxy->exec(), '会话结束后的 exec 不得作用于旧事务');

            $proxy->multi();
            $proxy->set($key, 'B');
            $this->assertSame([true], $proxy->exec());
            $this->assertSame('B', $proxy->get($key));

            $proxy->multi();
            $proxy->set($key, 'C');
            $this->assertTrue($proxy->close());
            $this->assertFalse($proxy->exec());
            $this->assertSame('B', $proxy->get($key));
            $proxy->del($key);
        });
    }

    /**
     * 事务中命令抛错：当前连接被关闭丢弃，其他协程进行中的事务不受影响。
     */
    public function testCommandErrorInsideTransactionDoesNotAffectOtherCoroutine(): void
    {
        $proxy = $this->createProxy(['max_active' => 3]);
        $otherKey = self::KEY_PREFIX . 'error:other';

        $this->runInCoroutine(function () use ($proxy, $otherKey): void {
            $entered = new Channel(1);
            $resume = new Channel(1);
            $other = new Channel(1);
            Coroutine::create(function () use ($proxy, $otherKey, $entered, $resume, $other): void {
                $proxy->multi();
                $proxy->set($otherKey, 'committed');
                $entered->push(true);
                $resume->pop(30.0);
                $other->push($proxy->exec());
            });
            $this->assertTrue($entered->pop(30.0));

            $proxy->multi();
            $proxy->set(self::KEY_PREFIX . 'error:mine', 'queued');
            $thrown = null;
            try {
                $proxy->noSuchRedisMethod();
            } catch (Throwable $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, '未定义的命令应抛错');
            $this->assertStringContainsString('noSuchRedisMethod', (string) $thrown?->getMessage());
            $this->assertFalse($proxy->get(self::KEY_PREFIX . 'error:mine'));

            $resume->push(true);
            $this->assertSame([true], $other->pop(30.0));
            $this->assertSame('committed', $proxy->get($otherKey));
            $proxy->del($otherKey);
        });
    }

    /**
     * Redis 不支持嵌套 MULTI：同一协程再次 multi() 不会开启新事务，内层 exec() 会把外层已入队的命令一并提交，
     * 外层随后的命令脱离事务立即执行，外层 exec() 静默返回 false。代理目前不做嵌套防护，这里固定该现状。
     */
    public function testNestedMultiCommitsOuterCommandsEarly(): void
    {
        $proxy = $this->createProxy(['min_active' => 1, 'max_active' => 1]);
        $key = self::KEY_PREFIX . 'nested';

        $this->runInCoroutine(function () use ($proxy, $key): void {
            $proxy->multi();
            $proxy->set($key . ':a', '1');
            $proxy->multi();
            $proxy->set($key . ':b', '2');
            $this->assertSame([true, true], $proxy->exec(), '内层 exec 提交了外层与内层的全部命令');
            $proxy->set($key . ':c', '3');
            $this->assertFalse($proxy->exec(), '外层 exec 不发网络请求，返回 false');
            $this->assertSame('3', $proxy->get($key . ':c'), '外层 exec 之前的命令已立即生效');

            // 之后的连接状态干净
            $proxy->multi();
            $proxy->incr($key . ':counter');
            $this->assertSame([1], $proxy->exec());
            $this->assertFalse($proxy->exec());
            $proxy->del($key . ':a', $key . ':b', $key . ':c', $key . ':counter');
        });
    }

    /**
     * max_active=1 时，持有事务的协程若等待一个同样需要连接的子协程：子协程在 wait_timeout 后抛 PoolException，
     * 父事务不受影响。跨协程共享同一事务不受支持。
     */
    public function testChildCoroutineTimesOutWhenParentHoldsTheOnlyConnection(): void
    {
        $proxy = $this->createProxy(['min_active' => 1, 'max_active' => 1, 'wait_timeout' => 0.2]);
        $key = self::KEY_PREFIX . 'exhaust';

        $this->runInCoroutine(function () use ($proxy, $key): void {
            $proxy->multi();
            $proxy->set($key, 'queued');

            $child = new Channel(1);
            Coroutine::create(function () use ($proxy, $key, $child): void {
                try {
                    $child->push($proxy->get($key));
                } catch (Throwable $e) {
                    $child->push($e);
                }
            });
            $this->assertInstanceOf(PoolException::class, $child->pop(30.0));

            $this->assertSame([true], $proxy->exec());
            $this->assertSame('queued', $proxy->get($key));
            $this->assertTrue($proxy->ping());
            $proxy->del($key);
        });
    }

    /**
     * 重复 exec()/discard()、入队错误（EXECABORT）、事务内运行时错误都不会把连接留在异常状态。
     */
    public function testMalformedTransactionCallsLeaveConnectionClean(): void
    {
        $proxy = $this->createProxy(['min_active' => 1, 'max_active' => 1]);
        $key = self::KEY_PREFIX . 'malformed';

        $this->runInCoroutine(function () use ($proxy, $key): void {
            $proxy->multi();
            $proxy->set($key . ':a', '1');
            $this->assertSame([true], $proxy->exec());
            $this->assertFalse($proxy->exec(), '事务外 exec 不发网络请求，返回 false');
            $this->assertFalse($proxy->discard());

            $proxy->multi();
            $proxy->set($key . ':b', '1');
            $proxy->rawCommand('NO-SUCH-COMMAND');
            $this->assertFalse($proxy->exec(), '入队错误会让整个事务被丢弃');
            $this->assertFalse($proxy->get($key . ':b'));

            $proxy->set($key . ':s', 'string');
            $proxy->multi();
            $proxy->incr($key . ':s');
            $proxy->set($key . ':c', '1');
            $this->assertSame([false, true], $proxy->exec(), 'Redis 不回滚运行时出错的命令，其余命令照常提交');
            $this->assertSame('1', $proxy->get($key . ':c'));

            $proxy->multi();
            $proxy->discard();
            $this->assertFalse($proxy->discard());
            $this->assertTrue($proxy->ping());
            $proxy->del($key . ':a', $key . ':b', $key . ':c', $key . ':s');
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

    /**
     * 每个用例使用独立的连接名与连接池。
     * @param array<string, mixed> $pool
     */
    private function createProxy(array $pool = []): RedisProxy
    {
        $name = 'tx_' . uniqid();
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
