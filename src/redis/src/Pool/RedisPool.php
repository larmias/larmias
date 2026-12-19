<?php

declare(strict_types=1);

namespace Larmias\Redis\Pool;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Pool\Pool;
use RuntimeException;
use Throwable;

class RedisPool extends Pool
{
    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $config
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container, array $options = [], protected array $config = [])
    {
        parent::__construct($this->container, $options);
    }

    public function release(ConnectionInterface $connection): bool
    {
        try {
            if ($connection instanceof RedisConnection) {
                $connection->closeIfExposed();
            }
        } catch (Throwable $e) {
            $this->disConnection($connection);
            throw $e;
        }
        return parent::release($connection);
    }

    public function get(): RedisConnection
    {
        $connection = parent::get();
        if (! $connection instanceof RedisConnection) {
            throw new RuntimeException('Redis pool returned an unexpected connection type.');
        }
        return $connection;
    }

    public function createConnection(): ConnectionInterface
    {
        return new RedisConnection($this->config);
    }
}
