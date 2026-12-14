<?php

declare(strict_types=1);

namespace Larmias\Task\Client;

use Larmias\Client\Constants;
use Larmias\Client\Runtime;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\SharedMemory\Client\Connection as SmConnection;
use Larmias\SharedMemory\Message\Result;
use Larmias\Task\Exceptions\TaskException;
use Larmias\Task\Task;
use Throwable;

use function array_key_exists;
use function array_merge;
use function bin2hex;
use function call_user_func_array;
use function implode;
use function is_array;
use function is_callable;
use function is_string;
use function Larmias\Support\format_exception;
use function Larmias\Support\println;
use function max;
use function random_bytes;
use function sprintf;

class Connection
{
    protected ?SyncWait $syncWait = null;

    protected SmConnection $smConn;

    /**
     * @var array<string, array{callback: callable, once: bool}>
     */
    protected array $callbacks = [];

    /**
     * 已发送命令的错误清理回调，key 为命令 id.
     * @var array<string, callable>
     */
    protected array $pendingCommands = [];

    protected int $commandSeq = 0;

    /**
     * @var callable[]
     */
    protected array $connectCallbacks = [];

    /**
     * @param array<string, mixed> $options
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container, array $options = [])
    {
        $options['async'] = true;
        $options['sync_notify'] = false;
        $options['auto_connect'] = false;
        $options['timeout'] = $options['timeout'] ?? 3;
        $options['event'] = array_merge($options['event'] ?? [], [
            Constants::EVENT_CONNECT => fn (SmConnection $conn) => $this->handleConnect($conn),
        ]);

        $this->hydrateRuntime($container);
        $this->smConn = new SmConnection($options);
    }

    /**
     * 建立（或维持）异步连接。
     * @throws TaskException
     */
    public function connect(): bool
    {
        // 容器实例可能在 master 中被创建后 fork 到 worker，连接前重新补齐 Runtime
        $this->hydrateRuntime($this->container);

        try {
            if (! $this->smConn->isConnected() && ! $this->smConn->connect()) {
                throw new TaskException('Unable to connect to the shared memory server');
            }
        } catch (TaskException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new TaskException('Unable to connect to the shared memory server', 0, $e);
        }

        if (! $this->smConn->isAsync()) {
            throw new TaskException('Task client requires an async connection, run it inside a worker event loop');
        }

        return true;
    }

    /**
     * 连接成功后回调（首次连接与重连都会触发）。
     */
    public function onConnect(callable $callback): self
    {
        $this->connectCallbacks[] = $callback;
        if ($this->smConn->isConnected()) {
            $callback($this);
        }
        return $this;
    }

    public function prepareWait(string $taskId): void
    {
        $this->syncWait()->add($taskId);
    }

    public function cancelWait(string $taskId): void
    {
        $this->syncWait()->cancel($taskId);
    }

    /**
     * @throws Throwable
     */
    public function waitFor(string $taskId): mixed
    {
        return $this->syncWait()->wait($taskId);
    }

    public function canWait(): bool
    {
        try {
            return $this->syncWait()->isSupported();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @throws TaskException
     */
    public function publish(Task $task): bool
    {
        $this->connect();

        // 发布成功不回包，只有失败时服务端才发送错误帧
        return $this->smConn->sendCommand('task:publish', [$task], $task->getId());
    }

    /**
     * @param array<int, mixed> $callbacks
     * @throws TaskException
     */
    public function subscribe(string $name, array $callbacks, int $slots = 1): bool
    {
        if (! isset($callbacks[0], $callbacks[1]) || ! is_callable($callbacks[0]) || ! is_callable($callbacks[1])) {
            throw new TaskException('Subscribe requires two callbacks: ack and message');
        }

        $this->connect();
        $commandId = $this->nextCommandId();
        $this->listen(['subscribe', $name], $callbacks[0], true);
        $this->listen(['message', $name], $callbacks[1]);
        $this->pendingCommands[$commandId] = function () use ($name): void {
            unset($this->callbacks['subscribe.' . $name], $this->callbacks['message.' . $name]);
        };

        $sent = $this->smConn->sendCommand('task:subscribe', [$name, max(1, $slots)], $commandId);
        if (! $sent) {
            $this->cleanupCommand($commandId);
        }

        return $sent;
    }

    public function finish(string $taskId, bool $success = true, mixed $result = null, ?string $error = null): bool
    {
        // 执行完成时不应重新连接：新连接上已没有该任务的归属关系
        if (! $this->smConn->isConnected()) {
            return false;
        }

        return $this->smConn->sendCommand('task:finish', [$taskId, $success, $result, $error]);
    }

    /**
     * @throws TaskException
     */
    public function getInfo(?string $key, callable $callback): bool
    {
        $this->connect();
        $commandId = $this->nextCommandId();
        $name = (string) $key;
        $this->listen(['getInfo', $name], $callback, true);
        $this->pendingCommands[$commandId] = function () use ($name): void {
            unset($this->callbacks['getInfo.' . $name]);
        };

        $sent = $this->smConn->sendCommand('task:getInfo', [$key], $commandId);
        if (! $sent) {
            $this->cleanupCommand($commandId);
        }

        return $sent;
    }

    /**
     * @throws TaskException
     */
    public function setInfo(string $key, mixed $value, ?callable $callback = null): bool
    {
        if (! $this->smConn->isConnected()) {
            try {
                $this->connect();
            } catch (TaskException $e) {
                println(format_exception($e));
                return false;
            }
        }

        $commandId = $this->nextCommandId();
        if ($callback !== null) {
            $this->listen(['setInfo', $key], $callback, true);
            $this->pendingCommands[$commandId] = function () use ($key): void {
                unset($this->callbacks['setInfo.' . $key]);
            };
        }

        $sent = $this->smConn->isConnected()
            && $this->smConn->sendCommand('task:setInfo', [$key, $value], $commandId);
        if (! $sent) {
            $this->cleanupCommand($commandId);
        }

        return $sent;
    }

    public function close(): bool
    {
        return $this->smConn->close();
    }

    protected function nextCommandId(): string
    {
        return sprintf('cmd-%d-%s', ++$this->commandSeq, bin2hex(random_bytes(4)));
    }

    protected function cleanupCommand(string $commandId): void
    {
        if (! isset($this->pendingCommands[$commandId])) {
            return;
        }

        $cleanup = $this->pendingCommands[$commandId];
        unset($this->pendingCommands[$commandId]);
        $cleanup();
    }

    /**
     * 惰性解析同步等待器：容器可能先在 master 中创建连接（此时引擎上下文尚未绑定）.
     */
    protected function syncWait(): SyncWait
    {
        return $this->syncWait ??= $this->container->get(SyncWait::class);
    }

    /**
     * 引擎 worker 中 Client Runtime 默认未绑定，任务客户端自行从容器补齐.
     */
    protected function hydrateRuntime(ContainerInterface $container): void
    {
        try {
            if (Runtime::getEventLoop() === null && $container->has(EventLoopInterface::class)) {
                Runtime::setEventLoop($container->get(EventLoopInterface::class));
            }
            if (Runtime::getTimer() === null && $container->has(TimerInterface::class)) {
                Runtime::setTimer($container->get(TimerInterface::class));
            }
            if (Runtime::getCoroutine() === null && $container->has(CoroutineInterface::class)) {
                Runtime::setCoroutine($container->get(CoroutineInterface::class));
            }
        } catch (Throwable $e) {
            println(format_exception($e));
        }
    }

    protected function handleConnect(SmConnection $conn): void
    {
        $conn->on(Constants::EVENT_DATA, function (mixed $data): void {
            $this->handleData($data);
        });

        foreach ($this->connectCallbacks as $callback) {
            try {
                $callback($this);
            } catch (Throwable $e) {
                println(format_exception($e));
            }
        }
    }

    protected function handleData(mixed $data): void
    {
        if (! is_string($data)) {
            return;
        }

        try {
            $result = Result::parse($data);
        } catch (Throwable) {
            // 非结果帧（例如服务端错误帧）直接忽略，避免中断事件循环
            return;
        }

        if (! $result->success) {
            $message = is_string($result->data) ? $result->data : 'Task command failed';
            if ($result->id !== null && $this->syncWait()->has($result->id)) {
                $this->syncWait()->fail($result->id, new TaskException($message));
            } else {
                // 命令失败时清理一次性回调，避免监听器永久残留
                if ($result->id !== null) {
                    $this->cleanupCommand((string) $result->id);
                }
                println('[task] ' . $message);
            }
            return;
        }

        // 命令成功回包后不再需要错误清理
        if ($result->id !== null) {
            unset($this->pendingCommands[(string) $result->id]);
        }

        if (! is_array($result->data) || ! isset($result->data['type'])) {
            return;
        }

        switch ($result->data['type']) {
            case 'subscribe':
                if (isset($result->data['name'])) {
                    $this->triggerEvent(['subscribe', (string) $result->data['name']], $result->data);
                }
                break;
            case 'getInfo':
                if (array_key_exists('key', $result->data)) {
                    $this->triggerEvent(['getInfo', (string) ($result->data['key'] ?? '')], $result->data['value'] ?? null);
                }
                break;
            case 'setInfo':
                if (isset($result->data['key'])) {
                    $this->triggerEvent(['setInfo', (string) $result->data['key']], $result->data);
                }
                break;
            case 'message':
                if (isset($result->data['name'])) {
                    $this->triggerEvent(['message', (string) $result->data['name']], $result->data);
                }
                break;
            case 'finish':
                if (isset($result->data['task_id'])) {
                    $this->taskFinish(
                        (string) $result->data['task_id'],
                        (bool) ($result->data['success'] ?? true),
                        $result->data['result'] ?? null,
                        isset($result->data['error']) && is_string($result->data['error']) ? $result->data['error'] : null,
                    );
                }
                break;
        }
    }

    protected function taskFinish(string $taskId, bool $success, mixed $result, ?string $error): void
    {
        if ($success) {
            $this->syncWait()->done($taskId, $result);
            return;
        }

        if (! $this->syncWait()->has($taskId)) {
            println(sprintf('[task] task %s failed: %s', $taskId, $error ?? 'unknown error'));
            return;
        }

        $this->syncWait()->fail($taskId, new TaskException($error ?? 'Task execution failed'));
    }

    /**
     * @param array<int, string>|string $name
     */
    protected function listen(array|string $name, ?callable $callback = null, bool $once = false): void
    {
        if (is_array($name)) {
            $name = implode('.', $name);
        }
        if ($callback !== null) {
            $this->callbacks[$name] = ['callback' => $callback, 'once' => $once];
        }
    }

    /**
     * @param array<int, string>|string $name
     */
    protected function triggerEvent(array|string $name, mixed ...$args): mixed
    {
        if (is_array($name)) {
            $name = implode('.', $name);
        }
        if (! isset($this->callbacks[$name])) {
            return false;
        }

        $event = $this->callbacks[$name];
        if ($event['once']) {
            unset($this->callbacks[$name]);
        }

        return call_user_func_array($event['callback'], $args);
    }
}
