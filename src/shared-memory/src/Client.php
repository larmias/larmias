<?php

declare(strict_types=1);

namespace Larmias\SharedMemory;

use Larmias\SharedMemory\Client\ClientFactory;
use Larmias\SharedMemory\Client\Contracts\ClientInterface;
use Larmias\SharedMemory\Client\Proxy\Connection;
use Throwable;

class Client implements ClientInterface
{
    protected ?Connection $connection = null;

    public function __construct(protected ClientFactory $clientFactory)
    {
    }

    /**
     * @return Connection
     * @throws Throwable
     */
    public function getConnection(): Connection
    {
        if (!$this->connection) {
            $this->connection = $this->clientFactory->makeProxy();
        }

        return $this->connection;
    }

    /**
     * @param string $name
     * @param array $arguments
     * @return mixed
     * @throws Throwable
     */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->getConnection()->{$name}(...$arguments);
    }
}