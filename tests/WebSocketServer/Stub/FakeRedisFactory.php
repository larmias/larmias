<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer\Stub;

use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;

class FakeRedisFactory implements RedisFactoryInterface
{
    public function __construct(protected FakeRedis $redis)
    {
    }

    public function get(?string $name = null): ConnectionInterface
    {
        return $this->redis;
    }
}
