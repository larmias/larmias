<?php

declare(strict_types=1);

namespace Larmias\Pool;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Contracts\Pool\PoolException;
use Larmias\Contracts\Pool\PoolInterface;
use Larmias\Contracts\TimerInterface;
use Throwable;
use function time;
use function intval;
use function array_merge;

abstract class Pool implements PoolInterface
{
    /**
     * @var Channel
     */
    protected Channel $channel;

    protected ContextInterface $context;

    protected TimerInterface $timer;

    /**
     * @var CoroutineInterface|null
     */
    protected ?CoroutineInterface $coroutine = null;

    /**
     * @var int
     */
    protected int $connectionCount = 0;

    /**
     * @var int
     */
    protected int $heartbeatId = 0;

    /**
     * @var bool
     */
    protected bool $closed = false;

    /**
     * @var array
     */
    protected array $options = [
        'min_active' => 1,
        'max_active' => 10,
        'wait_timeout' => 3.0,
        'max_idle_time' => 60.0,
        'max_lifetime' => 0.0,
        'heartbeat' => 0.0,
        'close_on_destruct' => false,
    ];

    /**
     * @throws Throwable
     */
    public function __construct(
        protected ContainerInterface $container,
        array                        $options = []
    )
    {
        $this->context = $this->container->get(ContextInterface::class);
        $this->timer = $this->container->get(TimerInterface::class);

        $this->initOptions($options);
        $this->initialize();
    }

    /**
     * @return ConnectionInterface
     */
    public function get(): ConnectionInterface
    {
        if ($this->channel->isEmpty()) {
            if ($this->connectionCount < $this->options['max_active']) {
                return $this->getConnection();
            }
        }
        $connection = $this->channel->pop($this->options['wait_timeout']);
        if (!$connection) {
            throw new PoolException('Connection pool exhausted. Cannot establish new connection before wait timeout.');
        }
        try {
            if ($connection->isConnected() && $connection->reset()) {
                return $connection;
            }
        } catch (Throwable) {
            // A failed health check consumes the popped connection just like a false result.
        }
        // 断连或 reset 失败的连接都不能交给业务，断开后重建
        $this->disConnection($connection);
        return $this->getConnection();
    }

    /**
     * @param ConnectionInterface $connection
     * @return bool
     */
    public function release(ConnectionInterface $connection): bool
    {
        if ($this->channel->isFull()) {
            $this->disConnection($connection);
        } else {
            $connection->setLastActiveTime(time());
            if (!$this->channel->push($connection)) {
                $this->disConnection($connection);
            }
        }
        return true;
    }

    /**
     * @return bool
     */
    public function close(): bool
    {
        if ($this->closed) {
            return true;
        }
        $this->closed = true;
        if ($this->heartbeatId > 0) {
            $this->timer->del($this->heartbeatId);
        }

        $handler = function () {
            while (!$this->channel->isEmpty()) {
                $connection = $this->channel->pop($this->options['wait_timeout']);
                if ($connection) {
                    $this->disConnection($connection);
                }
            }
            $this->channel->close();
        };

        $this->runHandler($handler);
        return true;
    }

    /**
     * 获取创建的连接数
     * @return int
     */
    public function getConnectionCount(): int
    {
        return $this->connectionCount;
    }

    /**
     * 获取空闲连接数
     * @return int
     */
    public function getIdleCount(): int
    {
        return $this->channel->length();
    }

    /**
     * @return array
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @return void
     * @throws Throwable
     */
    protected function initialize(): void
    {
        $this->channel = new Channel($this->context, $this->container->get(ChannelFactoryInterface::class), $this->options['max_active']);
        $this->startHeartbeat();
        $handler = function () {
            $minActive = $this->options['min_active'];
            for ($i = 0; $i < $minActive; $i++) {
                $connection = $this->getConnection();
                if (!$this->channel->push($connection)) {
                    $this->disConnection($connection);
                }
            }
        };
        $this->runHandler($handler);
    }

    /**
     * @param array $options
     * @return void
     */
    protected function initOptions(array $options = []): void
    {
        $this->options = array_merge($this->options, $options);
        if (!$this->isCoroutine()) {
            $this->options['min_active'] = 1;
            $this->options['max_active'] = 1;
        }
    }

    /**
     * @return void
     */
    protected function startHeartbeat(): void
    {
        if ($this->options['heartbeat'] <= 0) {
            return;
        }
        $this->heartbeatId = $this->timer->tick(intval($this->options['heartbeat'] * 1000), function () {
            $this->checkLifetime();
            $this->checkMaxIdleTime();
        });
    }

    /**
     * @return void
     */
    protected function checkLifetime(): void
    {
        $now = time();
        $lifetime = $this->options['max_lifetime'];
        $length = $this->channel->length();
        for ($i = 0; $i < $length; $i++) {
            $connection = $this->channel->pop($this->options['wait_timeout']);
            if (!$connection) {
                continue;
            }
            if (!$connection->isConnected() || !$connection->ping() || ($lifetime > 0 && $now - $connection->getConnectTime() > $lifetime)) {
                $this->disConnection($connection);
            } else {
                $this->channel->push($connection);
            }
        }
    }

    /**
     * @return void
     */
    protected function checkMaxIdleTime(): void
    {
        $now = time();
        $connections = [];

        while (true) {
            if ($this->closed || $this->channel->isEmpty() || $this->connectionCount <= $this->options['min_active']) {
                break;
            }
            $connection = $this->channel->pop($this->options['wait_timeout']);
            if (!$connection) {
                continue;
            }
            $lastActiveTime = $connection->getLastActiveTime();
            if ($now - $lastActiveTime < $this->options['max_idle_time']) {
                $connections[] = $connection;
            } else {
                $this->disConnection($connection);
            }
        }

        /** @var ConnectionInterface $connection */
        foreach ($connections as $connection) {
            if (!$this->channel->push($connection)) {
                $this->disConnection($connection);
            }
        }
    }

    /**
     * @return ConnectionInterface
     */
    protected function getConnection(): ConnectionInterface
    {
        $now = time();
        $connection = $this->createConnection();
        $connection->setPool($this);
        $connection->setLastActiveTime($now);
        $connection->setConnectTime($now);
        $connection->connect();
        $this->connectionCount++;
        return $connection;
    }

    /**
     * @param ConnectionInterface $connection
     * @return void
     */
    protected function disConnection(ConnectionInterface $connection): void
    {
        $this->connectionCount--;
        $handler = function () use ($connection) {
            try {
                $connection->close();
            } catch (Throwable) {
            }
        };
        $this->runHandler($handler);
    }

    /**
     * @return bool
     */
    protected function isCoroutine(): bool
    {
        return $this->context->inCoroutine() && !$this->context->inFiber();
    }

    private function runHandler(callable $handler): void
    {
        if ($this->isCoroutine()) {
            $this->coroutine ??= $this->container->get(CoroutineInterface::class);
            $this->coroutine->create($handler);
        } else {
            $handler();
        }
    }

    public function __destruct()
    {
        if ($this->options['close_on_destruct']) {
            $this->close();
        }
    }
}
