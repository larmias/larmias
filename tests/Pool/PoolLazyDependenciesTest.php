<?php

declare(strict_types=1);

namespace LarmiasTest\Pool;

use Larmias\Context\ArrayContext;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Di\Container;
use Larmias\Pool\Connection;
use Larmias\Pool\Pool;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class PoolLazyDependenciesTest extends TestCase
{
    public function testPoolWorksWithoutTimerAndChannelFactoryBindings(): void
    {
        $container = new Container();
        $container->bind(ContextInterface::class, new ArrayContext());

        $pool = $this->makePool($container, ['min_active' => 1, 'max_active' => 1, 'wait_timeout' => 0.1, 'heartbeat' => 0.0]);

        $connection = $pool->get();
        self::assertInstanceOf(ConnectionInterface::class, $connection);
        self::assertTrue($pool->release($connection));
        self::assertTrue($pool->close());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function makePool(ContainerInterface $container, array $options): Pool
    {
        return new class($container, $options) extends Pool {
            public function createConnection(): ConnectionInterface
            {
                return new class extends Connection {
                    public function connect(): bool
                    {
                        return true;
                    }

                    public function isConnected(): bool
                    {
                        return true;
                    }

                    public function close(): bool
                    {
                        return true;
                    }
                };
            }
        };
    }
}
