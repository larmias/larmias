<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Stub;

use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;

class StubRedisFactory implements RedisFactoryInterface
{
    public function __construct(protected ConnectionInterface $connection)
    {
    }

    public function get(?string $name = null): ConnectionInterface
    {
        return $this->connection;
    }
}
