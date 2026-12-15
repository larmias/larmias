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
use function spl_object_id;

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
    private ?string $contextKey = null;

    /**
     * @param ContainerInterface $container
     * @param array $config
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container, protected array $config = [])
    {
        parent::__construct($container, $config);
    }

    public function __clone()
    {
        // 克隆实例必须使用独立上下文键，否则会与原型共享同一条租约
        $this->contextKey = null;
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
        // 按代理实例隔离，避免同一协程内交叉使用多个代理时取到别的代理保留的连接
        return $this->contextKey ??= 'client.tcp.connection.' . spl_object_id($this);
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
