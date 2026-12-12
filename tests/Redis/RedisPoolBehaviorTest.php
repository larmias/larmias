<?php

declare(strict_types=1);

namespace LarmiasTest\Redis;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Pool\Connection;
use Larmias\Pool\Pool;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Throwable;

#[Group('integration')]
/**
 * 池层回归：reset 返回 false 的连接不能交给业务，必须断开并重建（P1-11）。
 * @internal
 * @coversNothing
 */
class RedisPoolBehaviorTest extends TestCase
{
    #[DataProvider('resetFailures')]
    public function testGetRebuildsConnectionWhenResetFails(bool|Throwable $resetResult): void
    {
        $container = $this->container();
        $created = 0;

        $pool = new class($container, $created, $resetResult) extends Pool {
            public function __construct(ContainerInterface $container, private int &$created, private bool|Throwable $resetResult)
            {
                parent::__construct($container, [
                    'min_active' => 0,
                    'max_active' => 3,
                    'wait_timeout' => 0.1,
                    'heartbeat' => 0.0,
                ]);
            }

            public function createConnection(): ConnectionInterface
            {
                ++$this->created;
                return new class($this->resetResult) extends Connection {
                    public function __construct(private bool|Throwable $resetResult)
                    {
                    }

                    public function connect(): bool
                    {
                        return true;
                    }

                    public function isConnected(): bool
                    {
                        return true;
                    }

                    public function reset(): bool
                    {
                        if ($this->resetResult instanceof Throwable) {
                            throw $this->resetResult;
                        }
                        return $this->resetResult;
                    }

                    public function close(): bool
                    {
                        return true;
                    }
                };
            }
        };

        $first = $pool->get();
        $pool->release($first);
        $before = $created;

        // 从池中取出连接时 reset 返回 false，池必须丢弃并重建，而不是把坏连接交给业务
        $second = $pool->get();
        $this->assertSame(1, $pool->getConnectionCount());
        $this->assertGreaterThan($before, $created, 'reset 失败后应新建连接');
        $this->assertNotSame($first, $second, '返回的应是重建后的连接，而非 reset 失败的那条');
    }

    public static function resetFailures(): array
    {
        return [[false], [new RuntimeException('reset failed')]];
    }
}
