<?php

declare(strict_types=1);

namespace Larmias\Task;

use Closure;
use Larmias\Contracts\ContainerInterface;
use Larmias\Task\Client\Connection;
use Larmias\Task\Enum\WorkerStatus;
use Larmias\Task\Exceptions\TaskException;
use Throwable;

use function array_merge;
use function count;
use function explode;
use function getmypid;
use function is_array;
use function is_callable;
use function is_string;
use function json_encode;
use function Larmias\Support\format_exception;
use function Larmias\Support\println;
use function max;
use function method_exists;

class TaskWorker
{
    /**
     * @var array<string, mixed>
     */
    protected array $config = [
        'host' => '127.0.0.1',
        'port' => 2000,
        'password' => '',
    ];

    protected Connection $client;

    protected string $name;

    protected int $status = WorkerStatus::IDLE;

    /**
     * 服务端单次预取/在途任务上限.
     */
    protected int $slots = 1;

    /**
     * TaskWorker constructor.
     * @param array<string, mixed> $config
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container, array $config = [])
    {
        $this->config = array_merge($this->config, $config);
        $this->name = is_string($config['name'] ?? null) && $config['name'] !== ''
            ? $config['name']
            : 'task_worker.' . getmypid();
        $this->slots = max(1, (int) ($config['slots'] ?? 1));
        $this->client = new Connection($this->container, $this->config);
    }

    public function __destruct()
    {
        if (! isset($this->client)) {
            return;
        }

        try {
            $this->client->close();
        } catch (Throwable) {
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function setStatus(int $status): self
    {
        // Worker 状态由服务端在订阅/派发/finish 时维护，本地只记录用于 status() 查询
        $this->status = $status;
        return $this;
    }

    /**
     * @throws TaskException
     */
    public function run(): void
    {
        $this->client->onConnect(function (): void {
            $this->subscribe();
        });
        $this->client->connect();
    }

    public function stop(): void
    {
        $this->setStatus(WorkerStatus::STOP);
        try {
            $this->client->close();
        } catch (Throwable) {
        }
    }

    /**
     * @throws TaskException
     */
    protected function subscribe(): void
    {
        $this->client->subscribe($this->getName(), [
            function (): void {
                $this->setStatus(WorkerStatus::IDLE);
            },
            function (array $data): void {
                $this->handleMessage($data);
            },
        ], $this->slots);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function handleMessage(array $data): void
    {
        $tasks = $data['tasks'] ?? null;
        if (! is_array($tasks) || $tasks === []) {
            println('[task] invalid task payload');
            return;
        }

        $this->setStatus(WorkerStatus::RUNNING);
        try {
            foreach ($tasks as $payload) {
                if (is_array($payload)) {
                    $this->handleTaskPayload($payload);
                }
            }
        } finally {
            $this->setStatus(WorkerStatus::IDLE);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function handleTaskPayload(array $payload): void
    {
        $task = null;
        try {
            $task = Task::parse($payload);
            $this->runTask($task);
        } catch (Throwable $e) {
            println(format_exception($e));
            if ($task === null) {
                $this->finishInvalid($payload, $e);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function finishInvalid(array $payload, Throwable $error): void
    {
        $taskId = is_string($payload['id'] ?? null) ? $payload['id'] : '';
        if ($taskId === '') {
            return;
        }

        try {
            $this->client->finish($taskId, false, null, $error->getMessage());
        } catch (Throwable $e) {
            println(format_exception($e));
        }
    }

    protected function runTask(Task $task): void
    {
        $instance = null;
        $result = null;
        $success = true;
        $error = null;

        try {
            $handler = $task->getHandler();
            if (! is_callable($handler)) {
                [$class, $method] = $this->parseHandler($handler);
                $instance = $this->container->make($class, [], true);
                $handler = [$instance, $method];
            }

            $result = $this->container->invoke($handler, $task->getArgs());
            if ($instance !== null && method_exists($instance, 'onFinish')) {
                $instance->onFinish($task, $result);
            }
        } catch (Throwable $e) {
            $success = false;
            $error = $e;
            try {
                if ($instance !== null && method_exists($instance, 'onException')) {
                    $instance->onException($task, $e);
                }
            } catch (Throwable $hookException) {
                println(format_exception($hookException));
            }
            println(format_exception($e));
        } finally {
            $this->finishTask($task, $success, $result, $error);
        }
    }

    /**
     * @param array<array-key, mixed>|Closure|string $handler
     * @return array{0: string, 1: string}
     * @throws TaskException
     */
    protected function parseHandler(array|Closure|string $handler): array
    {
        if (is_string($handler)) {
            $handler = explode('@', $handler, 2);
        }

        if (! is_array($handler) || count($handler) !== 2 || ! is_string($handler[0] ?? null) || ! is_string($handler[1] ?? null)) {
            throw new TaskException('Invalid task handler, expected "Class@method" or [class, method]');
        }

        return [$handler[0], $handler[1]];
    }

    protected function finishTask(Task $task, bool $success, mixed $result, ?Throwable $error): void
    {
        if ($success) {
            try {
                json_encode($result, JSON_THROW_ON_ERROR);
            } catch (Throwable $e) {
                $success = false;
                $result = null;
                $error = new TaskException('Task result is not JSON serializable', 0, $e);
            }
        }

        try {
            $this->client->finish($task->getId(), $success, $result, $error?->getMessage());
        } catch (Throwable $e) {
            println(format_exception($e));
        }
    }
}
