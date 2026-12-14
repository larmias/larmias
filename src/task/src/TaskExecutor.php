<?php

declare(strict_types=1);

namespace Larmias\Task;

use Closure;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Task\Client\Connection;
use Larmias\Task\Contracts\TaskExecutorInterface;
use Larmias\Task\Exceptions\TaskException;
use Throwable;

use function is_array;

class TaskExecutor implements TaskExecutorInterface
{
    protected Connection $client;

    /**
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container, protected ConfigInterface $config)
    {
        $options = $this->config->get('task', []);
        $this->client = new Connection($this->container, is_array($options) ? $options : []);
    }

    /**
     * @param array<array-key, mixed>|Closure|string $handler
     * @param array<array-key, mixed> $args
     * @throws TaskException
     */
    public function execute(array|Closure|string $handler, array $args = []): bool
    {
        return $this->task(new Task($handler, $args));
    }

    /**
     * @param array<array-key, mixed>|Closure|string $handler
     * @param array<array-key, mixed> $args
     * @throws Throwable
     */
    public function syncExecute(array|Closure|string $handler, array $args = []): mixed
    {
        return $this->syncTask(new Task($handler, $args));
    }

    /**
     * @throws TaskException
     */
    public function task(Task $task): bool
    {
        return $this->publishTask($task, true);
    }

    /**
     * @throws Throwable
     */
    public function syncTask(Task $task): mixed
    {
        return $this->publishTask($task, false);
    }

    /**
     * @throws Throwable
     */
    public function publishTask(Task $task, bool $async = true): mixed
    {
        if ($async) {
            return $this->client->publish($task);
        }

        if (! $this->client->canWait()) {
            throw new TaskException('syncTask() requires a coroutine context');
        }

        $taskId = $task->getId();
        $this->client->prepareWait($taskId);
        try {
            if (! $this->client->publish($task)) {
                throw new TaskException('Failed to publish task: ' . $taskId);
            }
        } catch (Throwable $e) {
            $this->client->cancelWait($taskId);
            throw $e instanceof TaskException ? $e : new TaskException('Failed to publish task: ' . $taskId, 0, $e);
        }

        return $this->client->waitFor($taskId);
    }

    public function close(): void
    {
        $this->client->close();
    }
}
