<?php

declare(strict_types=1);

namespace Larmias\SharedMemory;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Tcp\ConnectionInterface;
use Larmias\Contracts\Tcp\OnCloseInterface;
use Larmias\Contracts\Tcp\OnConnectInterface;
use Larmias\Contracts\Tcp\OnReceiveInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Contracts\Worker\OnWorkerStartInterface;
use Larmias\Contracts\Worker\OnWorkerStopInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\SharedMemory\Contracts\AuthInterface;
use Larmias\SharedMemory\Contracts\CommandExecutorInterface;
use Larmias\SharedMemory\Contracts\LockerInterface;
use Larmias\SharedMemory\Contracts\LoggerInterface;
use Larmias\SharedMemory\Contracts\QueueInterface;
use Larmias\SharedMemory\Exceptions\AuthenticateException;
use Larmias\SharedMemory\Exceptions\ServerException;
use Larmias\SharedMemory\Message\Result;
use Throwable;

use function call_user_func_array;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_dir;
use function is_file;
use function Larmias\Support\format_exception;
use function max;
use function method_exists;
use function microtime;
use function mkdir;
use function serialize;
use function sprintf;
use function unserialize;

class Server implements OnWorkerStartInterface, OnWorkerStopInterface, OnConnectInterface, OnReceiveInterface, OnCloseInterface
{
    protected LoggerInterface $logger;

    protected string $persistFile = '';

    /**
     * 周期持久化间隔（秒），0 表示只在停机时持久化.
     */
    protected float $persistInterval = 0.0;

    protected float $lastPersistAt = 0.0;

    /**
     * @throws Throwable
     */
    public function __construct(
        protected ContainerInterface       $container,
        protected CommandExecutorInterface $executor,
        protected AuthInterface            $auth,
        protected TimerInterface           $timer,
        protected ContextInterface         $context,
        protected LockerInterface          $locker,
    )
    {
        Context::init($this->context);
        $this->logger = $this->container->get(LoggerInterface::class);
    }

    public function onWorkerStart(WorkerInterface $worker): void
    {
        // WorkerMan 习惯用 count、Swoole 习惯用 worker_num，取两者较大值校验
        $workerNum = (int)$worker->getSettings('worker_num', 1);
        if ($workerNum > 1) {
            throw new ServerException(sprintf('Shared memory server requires a single worker, got %d', $workerNum));
        }

        $this->persistFile = (string)$worker->getSettings('persist_file', '');
        $this->persistInterval = max(0.0, (float)$worker->getSettings('persist_interval', 0));
        $this->lastPersistAt = microtime(true);
        if ($this->persistFile !== '') {
            $this->restore();
        }

        $this->timer->tick($worker->getSettings('tick_interval', 1000), function () use ($worker) {
            try {
                // 持久化与 onTick 同处一把锁内，保证快照不会落在命令执行中间态
                $this->locker->tryLock(function () use ($worker): void {
                    $this->triggerCommand('onTick', [$worker]);
                    if ($this->persistInterval > 0 && microtime(true) - $this->lastPersistAt >= $this->persistInterval) {
                        $this->persist();
                    }
                });
            } catch (Throwable $e) {
                $this->logger->trace(format_exception($e), 'error');
            }
        });
    }

    public function onWorkerStop(WorkerInterface $worker): void
    {
        try {
            foreach (StoreManager::getStores('queue') as $queue) {
                if ($queue instanceof QueueInterface) {
                    $queue->requeueAllInFlight();
                }
            }

            if ($this->persistFile === '') {
                return;
            }

            $this->persist();
        } catch (Throwable $e) {
            $this->logger->trace(format_exception($e), 'error');
        }
    }

    public function onConnect(ConnectionInterface $connection): void
    {
        ConnectionManager::add($connection);
        $this->logger->trace('#' . $connection->getId() . ' Connected', 'info');
    }

    public function onReceive(ConnectionInterface $connection, mixed $data): void
    {
        $command = null;
        try {
            Context::setConnectId($connection->getId());
            $command = $this->executor->parse($data);
            $this->logger->trace('#' . $connection->getId() . ' Received command: ' . $command->name, 'info');
            $this->auth->check($command);
            // 锁内只执行命令，网络发送放到锁外，避免慢客户端阻塞全部连接
            $result = $this->locker->tryLock(fn() => $this->executor->execute($command));
            if ($result instanceof Result) {
                if ($result->silent) {
                    return;
                }
                $result->id = $command->id;
                $connection->send($result->toString());
            } else {
                $connection->send(Result::build($result, true, $command->id));
            }
        } catch (Throwable $e) {
            $this->handleException($connection, $e, $command?->id);
        }
    }

    public function onClose(ConnectionInterface $connection): void
    {
        try {
            Context::setConnectId($connection->getId());
            ConnectionManager::remove($connection);
            $this->locker->tryLock(fn() => $this->triggerCommand(__FUNCTION__, [$connection]));
            Context::clearConnectionData($connection->getId());
            $this->logger->trace('#' . $connection->getId() . ' Closed', 'info');
        } catch (Throwable $e) {
            $this->handleException($connection, $e);
        }
    }

    /**
     * 持久化当前所有可序列化存储.
     * @throws ServerException
     */
    protected function persist(): void
    {
        if ($this->persistFile === '') {
            return;
        }

        $directory = dirname($this->persistFile);
        if ($directory !== '' && !is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        // 按存储粒度尝试序列化，单个存储失败（例如含不可序列化的任务闭包）不影响其他存储，
        // 失败时沿用上一份快照，避免覆盖后丢失该存储的历史数据
        $previous = $this->readPersistedSnapshot();
        $data = [];
        foreach (StoreManager::export() as $select => $storeMap) {
            foreach ($storeMap as $name => $store) {
                try {
                    serialize($store);
                } catch (Throwable $e) {
                    $this->logger->trace(sprintf('Skip persisting store "%s/%s": %s', $select, $name, $e->getMessage()), 'warning');
                    if (isset($previous[$select][$name])) {
                        $data[$select][$name] = $previous[$select][$name];
                    }
                    continue;
                }
                $data[$select][$name] = $store;
            }
        }

        // 先写临时文件再原子替换，避免写到一半崩溃破坏快照
        $tmpFile = $this->persistFile . '.tmp';
        if (file_put_contents($tmpFile, serialize($data)) === false) {
            throw new ServerException(sprintf('Failed to persist shared memory to %s', $this->persistFile));
        }

        if (!rename($tmpFile, $this->persistFile)) {
            @unlink($tmpFile);
            throw new ServerException(sprintf('Failed to persist shared memory to %s', $this->persistFile));
        }

        $this->lastPersistAt = microtime(true);
        $this->logger->trace('Shared memory persisted: ' . $this->persistFile, 'info');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function readPersistedSnapshot(): array
    {
        if (!is_file($this->persistFile)) {
            return [];
        }

        $raw = @file_get_contents($this->persistFile);
        if ($raw === false || $raw === '') {
            return [];
        }

        $data = @unserialize($raw, ['allowed_classes' => true]);

        return is_array($data) ? $data : [];
    }

    protected function restore(): void
    {
        if (!is_file($this->persistFile)) {
            return;
        }

        $raw = file_get_contents($this->persistFile);
        if ($raw === false || $raw === '') {
            return;
        }

        $data = unserialize($raw, ['allowed_classes' => true]);
        if (!is_array($data)) {
            $this->logger->trace('Invalid shared memory persist file: ' . $this->persistFile, 'error');
            return;
        }

        StoreManager::import($data);
        $this->logger->trace('Shared memory restored: ' . $this->persistFile, 'info');
    }

    /**
     * @param array<int, mixed> $args
     */
    protected function triggerCommand(string $method, array $args = []): void
    {
        foreach ($this->executor->getCommands() as $command) {
            if (!method_exists($command, $method)) {
                continue;
            }
            try {
                call_user_func_array([$command, $method], $args);
            } catch (Throwable $e) {
                $this->logger->trace(format_exception($e), 'error');
            }
        }
    }

    protected function handleException(ConnectionInterface $connection, Throwable $e, ?string $id = null): void
    {
        $clientMessage = $e instanceof ServerException
            ? $e->getMessage()
            : 'Internal server error';
        try {
            // 错误回包同样在锁外发送
            $connection->send(Result::build($clientMessage, false, $id));
        } catch (Throwable) {
            // 连接可能已经关闭
        }
        if ($e instanceof AuthenticateException) {
            $connection->close();
        }
        // 客户端误用（命令名/参数/鉴权错误）只记一行，避免被刷日志；其余异常保留堆栈
        if ($e instanceof ServerException) {
            $this->logger->trace('#' . $connection->getId() . ' ' . $clientMessage, 'warning');
            return;
        }
        $this->logger->trace(format_exception($e), 'error');
    }
}
