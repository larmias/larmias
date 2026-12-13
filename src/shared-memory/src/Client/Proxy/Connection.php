<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Client\Proxy;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Contracts\Pool\PoolInterface;
use Larmias\Pool\Proxy;
use Larmias\SharedMemory\Client\Pool\ClientConnection;
use Larmias\SharedMemory\Client\Pool\ClientPool;
use Larmias\SharedMemory\ClientIDE;
use Throwable;

/**
 * @mixin ClientIDE
 */
class Connection extends Proxy
{
    /**
     * @param ContainerInterface $container
     * @param array $config
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container, protected array $config = [])
    {
        parent::__construct($container, $config);
    }

    /**
     * @param bool $hasContextConnection
     * @return ClientConnection
     */
    public function getConnection(bool $hasContextConnection = false): ClientConnection
    {
        if ($hasContextConnection) {
            $connection = $this->context->get($this->getContextKey());
            if ($connection instanceof ClientConnection) {
                return $connection;
            }
        }

        /** @var ClientConnection $connection */
        $connection = $this->acquire();
        return $connection;
    }

    /**
     * @param array $poolOptions
     * @param array $config
     * @return PoolInterface
     */
    protected function makePool(array $poolOptions, array $config): PoolInterface
    {
        return new ClientPool($this->container, $poolOptions, $config);
    }

    /**
     * @return string
     */
    protected function getContextKey(): string
    {
        return 'shared-memory.client.connection';
    }

    /**
     * select 之后整条协程复用同一连接（库名是连接级状态）
     * @param string $method
     * @return int
     */
    protected function leasePolicy(string $method): int
    {
        return $method === 'select' ? self::LEASE_KEEP : self::LEASE_NONE;
    }

    /**
     * select 只有返回 true 才值得保留连接
     * @param string $method
     * @param mixed $result
     * @return bool
     */
    protected function shouldRetain(string $method, mixed $result): bool
    {
        return $result === true;
    }

    /**
     * 保留连接时同步库名，避免下一条协程复用错库
     * @param string $method
     * @param array $arguments
     * @param ConnectionInterface $connection
     * @return void
     */
    protected function onRetained(string $method, array $arguments, ConnectionInterface $connection): void
    {
        if ($method === 'select' && isset($arguments[0]) && $connection instanceof ClientConnection) {
            $connection->setDatabase((string)$arguments[0]);
        }
    }
}
