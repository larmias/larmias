<?php

declare(strict_types=1);

namespace Larmias\Client\Proxy;

use Larmias\Client\Pool\TcpClientConnection;
use Larmias\Client\Pool\TcpClientPool;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Contracts\Pool\PoolInterface;
use Larmias\Pool\Proxy;
use Throwable;

/**
 * TCP 客户端连接池代理。
 *
 * 默认每次调用取还连接；`send()` 成功后连接会保留在协程上下文，
 * 由后续 `recv()` 在**同一条连接**上取响应，避免成对调用落到不同连接。
 *
 * @method bool connect()
 * @method int|false send(string $data, array $options = [])
 * @method mixed recv(array $options = [])
 * @method mixed sendAndRecv(string $data, array $options = [])
 * @method bool close()
 * @method bool destroy(bool $destroy = true)
 * @method bool reconnect()
 * @method bool ping()
 * @method bool isConnected()
 */
class TcpClient extends Proxy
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
     * @param array $poolOptions
     * @param array $config
     * @return PoolInterface
     */
    protected function makePool(array $poolOptions, array $config): PoolInterface
    {
        return new TcpClientPool($this->container, $poolOptions, $config);
    }

    /**
     * @return string
     */
    protected function getContextKey(): string
    {
        return 'client.tcp.connection';
    }

    /**
     * send 之后必须等 recv 在同一连接上取响应，recv 结束即归还
     * @param string $method
     * @return int
     */
    protected function leasePolicy(string $method): int
    {
        return match ($method) {
            'send' => self::LEASE_KEEP,
            'recv' => self::LEASE_CONSUME,
            default => self::LEASE_NONE,
        };
    }

    /**
     * 归还前先把脏连接关掉，避免它带着残帧回到空闲队列
     * @param ConnectionInterface $connection
     * @return void
     */
    protected function releaseConnection(ConnectionInterface $connection): void
    {
        if ($connection instanceof TcpClientConnection && !$connection->reset()) {
            $connection->close();
        }

        $connection->release();
    }
}
