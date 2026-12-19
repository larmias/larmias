<?php

declare(strict_types=1);

namespace Larmias\Redis;

use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;

/**
 * @mixin \Redis
 */
class Redis
{
    protected ?string $name = null;

    public function __construct(protected RedisFactoryInterface $factory)
    {
    }

    /**
     * @param array<int, mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->getConnection()->{$name}(...$arguments);
    }

    public function getConnection(): ConnectionInterface
    {
        return $this->factory->get($this->name);
    }
}
