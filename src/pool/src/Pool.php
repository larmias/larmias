<?php

declare(strict_types=1);

namespace Larmias\Pool;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Contracts\Pool\PoolException;
use Larmias\Contracts\Pool\PoolInterface;
use Larmias\Contracts\TimerInterface;
use Throwable;

use function array_filter;
use function array_merge;
use function array_values;
use function intval;
use function max;
use function min;
use function time;

abstract class Pool implements PoolInterface
{
    /**
     * 主通道：首次使用时才创建。非协程池为 SplQueue；协程池为协程 Channel。
     */
    protected ?Channel $channel = null;

    /**
     * 同步通道：池从非协程升级为协程模式时，原有的阻塞连接整体挪到这里，只服务于协程外的借用。
     */
    protected ?Channel $syncChannel = null;

    protected ?TimerInterface $timer = null;

    protected ?CoroutineInterface $coroutine = null;

    protected int $connectionCount = 0;

    protected int $heartbeatId = 0;

    protected bool $closed = false;

    /**
     * 是否按协程模式运行：协程 Channel、可等待、预热 min_active 条。
     */
    protected bool $coroutineMode = false;

    /**
     * @var array<string, mixed>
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
     * @param array<string, mixed> $options
     * @throws Throwable
     */
    public function __construct(
        protected ContainerInterface $container,
        array $options = []
    ) {
        if ($this->container->has(CoroutineInterface::class)) {
            $coroutine = $this->container->get(CoroutineInterface::class);
            if ($coroutine instanceof CoroutineInterface) {
                $this->coroutine = $coroutine;
            }
        }

        $this->initOptions($options);
        $this->initialize();
    }

    public function __destruct()
    {
        if ($this->options['close_on_destruct']) {
            $this->close();
        }
    }

    public function get(): ConnectionInterface
    {
        $this->ensureChannel();
        $lane = $this->borrowLane();
        if ($lane->isEmpty()) {
            if ($this->connectionCount < $this->maxActive()) {
                return $this->getConnection();
            }
        }
        $connection = $lane->pop($this->waitTimeout());
        if (! $connection) {
            throw new PoolException('Connection pool exhausted. Cannot establish new connection before wait timeout.');
        }
        try {
            if ($connection->isConnected() && $connection->reset()) {
                $this->markBorrowed($connection);
                return $connection;
            }
        } catch (Throwable) {
            // A failed health check consumes the popped connection just like a false result.
        }
        // 断连或 reset 失败的连接都不能交给业务，断开后重建
        $this->disConnection($connection);
        return $this->getConnection();
    }

    public function release(ConnectionInterface $connection): bool
    {
        if ($connection instanceof Connection) {
            if ($connection->isInPool()) {
                // 同一条连接重复归还（例如上下文里的连接被手动归还后 defer 又归还一次），直接忽略
                return true;
            }
            $connection->setInPool(true);
        }
        $connection->setLastActiveTime(time());
        $lane = $this->laneFor($connection);
        if ($lane === null || $lane->isFull() || ! $lane->push($connection)) {
            $this->disConnection($connection);
        }
        return true;
    }

    public function close(): bool
    {
        if ($this->closed) {
            return true;
        }
        $this->closed = true;
        if ($this->heartbeatId > 0) {
            $this->timer?->del($this->heartbeatId);
        }

        $handler = function () {
            foreach ($this->lanes() as $lane) {
                if ($lane->isCoroutine() && ! $this->isCoroutine()) {
                    // 协程通道只能在协程内 pop：直接关闭，连接随对象析构关闭
                    $lane->close();
                    continue;
                }
                while (! $lane->isEmpty()) {
                    $connection = $lane->pop($this->waitTimeout());
                    if ($connection) {
                        $this->disConnection($connection);
                    }
                }
                $lane->close();
            }
        };

        $this->runHandler($handler);
        return true;
    }

    /**
     * 获取创建的连接数.
     */
    public function getConnectionCount(): int
    {
        return $this->connectionCount;
    }

    /**
     * 获取空闲连接数.
     */
    public function getIdleCount(): int
    {
        $count = 0;
        foreach ($this->lanes() as $lane) {
            $count += $lane->length();
        }
        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    protected function initialize(): void
    {
        $this->startHeartbeat();
    }

    /**
     * 首次使用时确定运行模式；非协程阶段建出的池首次在协程内使用时升级为协程模式。
     */
    protected function ensureChannel(): void
    {
        if ($this->channel === null) {
            $this->coroutineMode = $this->isCoroutine();
            $this->channel = $this->createChannel();
            $this->warmUp();
            return;
        }
        if (! $this->coroutineMode && $this->isCoroutine()) {
            $this->switchToCoroutineMode();
        }
    }

    /**
     * 非协程阶段创建的连接是阻塞 socket，协程内使用会卡住整个事件循环：
     * 原通道整体挪作同步通道（只给协程外的借用用），协程内的借用走新建的协程通道。
     */
    protected function switchToCoroutineMode(): void
    {
        $this->syncChannel = $this->channel;
        $this->coroutineMode = true;
        $this->channel = $this->createChannel();
    }

    protected function createChannel(): Channel
    {
        // 定时器与通道工厂仅在需要时解析：CLI（迁移等）无引擎协程环境时不必依赖它们
        $channelFactory = $this->isCoroutine() ? $this->container->get(ChannelFactoryInterface::class) : null;
        return new Channel($this->coroutine, $channelFactory, $this->maxActive());
    }

    /**
     * 当前借用应走的通道：协程池在协程外不能使用协程 Channel，只能从同步通道取。
     */
    protected function borrowLane(): Channel
    {
        if ($this->coroutineMode && ! $this->isCoroutine()) {
            // 协程池在协程外不能使用协程 Channel：从同步通道取，首次使用时创建
            return $this->syncChannel ??= $this->createChannel();
        }
        return $this->channel;
    }

    /**
     * 归还应走的通道：协程内创建的连接进协程通道，阻塞 socket 只进同步通道。
     */
    protected function laneFor(ConnectionInterface $connection): ?Channel
    {
        if ($this->syncChannel === null) {
            return $this->channel;
        }
        return $connection instanceof Connection && $connection->isCoroutineIo() ? $this->channel : $this->syncChannel;
    }

    /**
     * @return Channel[]
     */
    protected function lanes(): array
    {
        return array_values(array_filter([$this->channel, $this->syncChannel], static fn (?Channel $lane): bool => $lane !== null));
    }

    /**
     * @throws Throwable
     */
    protected function warmUp(): void
    {
        // 同步环境只需一条连接
        $minActive = $this->coroutineMode ? (int) $this->options['min_active'] : min(1, (int) $this->options['min_active']);
        if ($minActive <= 0) {
            return;
        }
        $handler = function () use ($minActive) {
            for ($i = 0; $i < $minActive; ++$i) {
                if ($this->connectionCount >= $this->maxActive()) {
                    break;
                }
                $connection = $this->getConnection();
                if ($connection instanceof Connection) {
                    $connection->setInPool(true);
                }
                if (! $this->channel->push($connection)) {
                    $this->disConnection($connection);
                }
            }
        };
        $this->runHandler($handler);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function initOptions(array $options = []): void
    {
        $this->options = array_merge($this->options, $options);
    }

    protected function maxActive(): int
    {
        return max(1, (int) $this->options['max_active']);
    }

    protected function waitTimeout(): float
    {
        return (float) $this->options['wait_timeout'];
    }

    protected function markBorrowed(ConnectionInterface $connection): void
    {
        if ($connection instanceof Connection) {
            $connection->setInPool(false);
        }
    }

    protected function startHeartbeat(): void
    {
        if ($this->options['heartbeat'] <= 0) {
            return;
        }
        $this->timer ??= $this->container->get(TimerInterface::class);
        $this->heartbeatId = $this->timer->tick(intval($this->options['heartbeat'] * 1000), function () {
            $this->checkLifetime();
            $this->checkMaxIdleTime();
        });
    }

    protected function checkLifetime(): void
    {
        $now = time();
        $lifetime = $this->options['max_lifetime'];
        foreach ($this->lanes() as $lane) {
            if ($lane->isCoroutine() && ! $this->isCoroutine()) {
                continue;
            }
            $length = $lane->length();
            for ($i = 0; $i < $length; ++$i) {
                $connection = $lane->pop($this->waitTimeout());
                if (! $connection) {
                    continue;
                }
                if (! $connection->isConnected() || ! $connection->ping() || ($lifetime > 0 && $now - $connection->getConnectTime() > $lifetime)) {
                    $this->disConnection($connection);
                } else {
                    $lane->push($connection);
                }
            }
        }
    }

    protected function checkMaxIdleTime(): void
    {
        $now = time();
        foreach ($this->lanes() as $lane) {
            if ($lane->isCoroutine() && ! $this->isCoroutine()) {
                continue;
            }
            $connections = [];
            while (true) {
                if ($this->closed || $lane->isEmpty() || $this->connectionCount <= $this->options['min_active']) {
                    break;
                }
                $connection = $lane->pop($this->waitTimeout());
                if (! $connection) {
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
                if (! $lane->push($connection)) {
                    $this->disConnection($connection);
                }
            }
        }
    }

    protected function getConnection(): ConnectionInterface
    {
        // 先占用名额再建连：connect() 在协程内会让出执行权，否则并发借连接时都会判定未达 max_active
        ++$this->connectionCount;
        $connection = $this->createConnection();
        $connection->setPool($this);
        if ($connection instanceof Connection) {
            // 记录创建时机：只有在协程内建立的 socket 才是协程化的
            $connection->setCoroutineIo($this->isCoroutine());
        }
        try {
            $now = time();
            $connection->setLastActiveTime($now);
            $connection->setConnectTime($now);
            $connection->connect();
        } catch (Throwable $e) {
            --$this->connectionCount;
            try {
                $connection->close();
            } catch (Throwable) {
            }
            throw $e;
        }
        return $connection;
    }

    protected function disConnection(ConnectionInterface $connection): void
    {
        --$this->connectionCount;
        $handler = function () use ($connection) {
            try {
                $connection->close();
            } catch (Throwable) {
            }
        };
        $this->runHandler($handler);
    }

    protected function isCoroutine(): bool
    {
        return $this->coroutine?->isTrueAsync() ?? false;
    }

    private function runHandler(callable $handler): void
    {
        if ($this->coroutine !== null && $this->coroutine->isTrueAsync()) {
            $this->coroutine->create($handler);
            return;
        }
        $handler();
    }
}
