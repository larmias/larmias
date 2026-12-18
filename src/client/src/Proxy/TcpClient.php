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
 * @method false|int send(string $data, array $options = [])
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
     * @param array<string, mixed> $config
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
     * 异步回调读取在响应完成前保持租约，完成后只释放一次
     * @param array<int, mixed> $arguments
     * @return mixed
     */
    public function __call(string $name, array $arguments)
    {
        $contextKey = $this->getContextKey();
        $retained = $this->context->get($contextKey);
        $reuse = $retained instanceof ConnectionInterface;
        $connection = $reuse ? $retained : $this->pool->get();
        $explicit = $reuse && $this->isExplicitLease($contextKey);
        $policy = $this->leasePolicy($name);

        $deferred = $connection instanceof TcpClientConnection
            && $connection->supportsDeferredCallback($name, $arguments);
        $state = new class {
            private bool $completed = false;

            private bool $returned = false;

            private bool $released = false;

            public function isCompleted(): bool
            {
                return $this->completed;
            }

            public function markCompleted(): void
            {
                $this->completed = true;
            }

            public function isReturned(): bool
            {
                return $this->returned;
            }

            public function markReturned(): void
            {
                $this->returned = true;
            }

            public function isReleased(): bool
            {
                return $this->released;
            }

            public function markReleased(): void
            {
                $this->released = true;
            }
        };
        $release = null;

        if ($deferred) {
            $optionsIndex = $name === 'sendAndRecv' ? 1 : 0;
            $userSuccess = $arguments[$optionsIndex]['success'];
            $release = function () use ($state, $connection, $contextKey, $reuse, $explicit, $policy): void {
                if ($state->isReleased() || $explicit) {
                    return;
                }
                $state->markReleased();
                if ($reuse) {
                    // 只有自动租约的 consume 才由回调完成释放，显式 use() 仍由最外层管理
                    if ($policy === self::LEASE_CONSUME && $this->context->get($contextKey) === $connection) {
                        $this->forget($contextKey, $connection);
                        $this->releaseConnection($connection);
                    }
                    return;
                }
                $this->releaseConnection($connection);
            };
            $arguments[$optionsIndex]['success'] = function (mixed $result) use ($userSuccess, $state, $release): mixed {
                try {
                    return $userSuccess($result);
                } finally {
                    $state->markCompleted();
                    if ($state->isReturned()) {
                        $release();
                    }
                }
            };
        }

        $result = null;
        $invoked = false;
        try {
            $result = $connection->{$name}(...$arguments);
            $invoked = true;
        } finally {
            if ($deferred) {
                if ($state->isCompleted() || ! $invoked) {
                    $release();
                }
            } elseif ($reuse) {
                if ($policy === self::LEASE_CONSUME && ! $explicit) {
                    $this->forget($contextKey, $connection);
                    $this->releaseConnection($connection);
                }
            } elseif ($policy === self::LEASE_KEEP && $invoked && $this->coroutine !== null && $this->shouldRetain($name, $result)) {
                $this->retain($contextKey, $connection);
                $this->onRetained($name, $arguments, $connection);
            } else {
                $this->releaseConnection($connection);
            }
            $state->markReturned();
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $poolOptions
     * @param array<string, mixed> $config
     */
    protected function makePool(array $poolOptions, array $config): PoolInterface
    {
        return new TcpClientPool($this->container, $poolOptions, $config);
    }

    protected function getContextKey(): string
    {
        // 按代理实例隔离，避免同一协程内交叉使用多个代理时取到别的代理保留的连接
        return $this->contextKey ??= 'client.tcp.connection.' . spl_object_id($this);
    }

    /**
     * send 之后必须等 recv 在同一连接上取响应，recv 结束即归还.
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
     * 归还前先把脏连接关掉，避免它带着残帧回到空闲队列.
     */
    protected function releaseConnection(ConnectionInterface $connection): void
    {
        if ($connection instanceof TcpClientConnection && ! $connection->reset()) {
            $connection->close();
        }

        $connection->release();
    }
}
