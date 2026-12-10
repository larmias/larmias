<?php

declare(strict_types=1);

namespace Larmias\Redis\Pool;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Pool\Pool;
use Throwable;

class RedisPool extends Pool
{
    /**
     * @param ContainerInterface $container
     * @param array $options
     * @param array $config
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

    /**
     * @return ConnectionInterface
     */
    public function createConnection(): ConnectionInterface
    {
        return new RedisConnection($this->config);
    }
}