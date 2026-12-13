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
use Larmias\SharedMemory\Exceptions\CommandException;
use Larmias\SharedMemory\Exceptions\ServerException;
use Larmias\SharedMemory\Message\Result;
use Throwable;
use function Larmias\Support\format_exception;
use function call_user_func_array;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_dir;
use function is_file;
use function max;
use function method_exists;
use function mkdir;
use function serialize;
use function sprintf;
use function unserialize;

class Server implements OnWorkerStartInterface, OnWorkerStopInterface, OnConnectInterface, OnReceiveInterface, OnCloseInterface
{
    /**
     * @var LoggerInterface
     */
    protected LoggerInterface $logger;

    /**
     * @var string
     */
    protected string $persistFile = '';

    /**
     * @param ContainerInterface $container
     * @param CommandExecutorInterface $executor
     * @param AuthInterface $auth
     * @param TimerInterface $timer
     * @param ContextInterface $context
     * @param LockerInterface $locker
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

    /**
     * @param WorkerInterface $worker
     * @return void
     */
    public function onWorkerStart(WorkerInterface $worker): void
    {
        // WorkerMan 习惯用 count、Swoole 习惯用 worker_num，取两者较大值校验
        $workerNum = max((int)$worker->getSettings('worker_num', 1), (int)$worker->getSettings('count', 1));
        if ($workerNum > 1) {
            throw new ServerException(sprintf('Shared memory server requires a single worker, got %d', $workerNum));
        }

        $this->persistFile = (string)$worker->getSettings('persist_file', '');
        if ($this->persistFile !== '') {
            $this->restore();
        }

        $this->timer->tick($worker->getSettings('tick_interval', 1000), function () use ($worker) {
            try {
                $this->locker->tryLock(fn() => $this->triggerCommand('onTick', [$worker]));
            } catch (Throwable $e) {
                $this->logger->trace(format_exception($e), 'error');
            }
        });
    }

    /**
     * @param WorkerInterface $worker
     * @return void
     */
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

            $directory = dirname($this->persistFile);
            if ($directory !== '' && !is_dir($directory)) {
                mkdir($directory, 0755, true);
            }

            if (file_put_contents($this->persistFile, serialize(StoreManager::export())) === false) {
                throw new ServerException(sprintf('Failed to persist shared memory to %s', $this->persistFile));
            }
            $this->logger->trace('Shared memory persisted: ' . $this->persistFile, 'info');
        } catch (Throwable $e) {
            $this->logger->trace(format_exception($e), 'error');
        }
    }

    /**
     * @param ConnectionInterface $connection
     * @return void
     */
    public function onConnect(ConnectionInterface $connection): void
    {
        ConnectionManager::add($connection);
        $this->logger->trace('#' . $connection->getId() . ' Connected', 'info');
    }

    /**
     * @param ConnectionInterface $connection
     * @param mixed $data
     * @return void
     */
    public function onReceive(ConnectionInterface $connection, mixed $data): void
    {
        $command = null;
        try {
            Context::setConnectId($connection->getId());
            $command = $this->executor->parse($data);
            $this->logger->trace('#' . $connection->getId() . ' Received command: ' . $command->name, 'info');
            $this->auth->check($command);
            $result = $this->locker->tryLock(fn() => $this->executor->execute($command));
            if ($result instanceof Result) {
                $result->id = $command->id;
                $connection->send($result->toString());
            } else {
                $connection->send(Result::build($result, true, $command->id));
            }
        } catch (Throwable $e) {
            $this->handleException($connection, $e, $command?->id);
        }
    }

    /**
     * @param ConnectionInterface $connection
     * @return void
     */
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
     * @return void
     */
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
     * @param string $method
     * @param array $args
     * @return void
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

    /**
     * @param ConnectionInterface $connection
     * @param Throwable $e
     * @param string|null $id
     * @return void
     */
    protected function handleException(ConnectionInterface $connection, Throwable $e, ?string $id = null): void
    {
        $clientMessage = $e instanceof CommandException || $e instanceof AuthenticateException || $e instanceof ServerException
            ? $e->getMessage()
            : 'Internal server error';
        try {
            $connection->send(Result::build($clientMessage, false, $id));
        } catch (Throwable) {
            // 连接可能已经关闭
        }
        if ($e instanceof AuthenticateException) {
            $connection->close();
        }
        // 客户端误用（命令名/参数/鉴权错误）只记一行，避免被刷日志；其余异常保留堆栈
        if ($e instanceof CommandException || $e instanceof AuthenticateException || $e instanceof ServerException) {
            $this->logger->trace('#' . $connection->getId() . ' ' . $clientMessage, 'warning');
            return;
        }
        $this->logger->trace(format_exception($e), 'error');
    }
}