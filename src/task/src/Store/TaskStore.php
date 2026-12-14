<?php

declare(strict_types=1);

namespace Larmias\Task\Store;

use Larmias\Task\Contracts\TaskStoreInterface;
use Larmias\Task\Enum\WorkerStatus;
use Larmias\Task\Task;
use SplPriorityQueue;

use function array_map;
use function array_merge;
use function count;
use function is_array;
use function max;
use function microtime;

class TaskStore implements TaskStoreInterface
{
    /**
     * @var SplPriorityQueue<int, array{task: array<string, mixed>|Task, id: null|int, attempts: int}>
     */
    protected SplPriorityQueue $scheduler;

    /**
     * 延迟重试队列，priority 为 -availableAt.
     * @var SplPriorityQueue<float, array{task: array<string, mixed>|Task, id: null|int, attempts: int}>
     */
    protected SplPriorityQueue $delayed;

    /**
     * @var array<int, array<string, mixed>>
     */
    protected array $clients = [];

    /**
     * @var array<string, array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int}>
     */
    protected array $tasks = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    protected array $failed = [];

    /**
     * @var array<string, int>
     */
    protected array $metrics = [
        'published' => 0,
        'completed' => 0,
        'failed' => 0,
        'retried' => 0,
        'expired' => 0,
        'rejected' => 0,
    ];

    protected int $timeout = 0;

    protected int $maxQueue = 0;

    protected int $maxRetries = 0;

    protected float $retryDelay = 0.0;

    protected int $maxFailed = 1000;

    public function __construct()
    {
        $this->scheduler = new SplPriorityQueue();
        $this->scheduler->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        $this->delayed = new SplPriorityQueue();
        $this->delayed->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $queue = [];
        $copy = clone $this->scheduler;
        $copy->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
        while (! $copy->isEmpty()) {
            $item = $copy->extract();
            $queue[] = [
                'priority' => $item['priority'],
                'task' => self::payload($item['data']['task']),
                'id' => $item['data']['id'] ?? null,
                'attempts' => $item['data']['attempts'],
            ];
        }

        $delayed = [];
        $copy = clone $this->delayed;
        $copy->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
        while (! $copy->isEmpty()) {
            $item = $copy->extract();
            $delayed[] = [
                'available_at' => -$item['priority'],
                'task' => self::payload($item['data']['task']),
                'id' => $item['data']['id'] ?? null,
                'attempts' => $item['data']['attempts'],
            ];
        }

        $tasks = [];
        foreach ($this->tasks as $taskId => $record) {
            $tasks[$taskId] = [
                'task' => self::payload($record['task']),
                'publisher' => $record['publisher'],
                'worker' => $record['worker'],
                'deadline' => $record['deadline'],
                'attempts' => $record['attempts'],
            ];
        }

        return [
            'queue' => $queue,
            'delayed' => $delayed,
            'tasks' => $tasks,
            'failed' => $this->failed,
            'timeout' => $this->timeout,
            'max_queue' => $this->maxQueue,
            'max_retries' => $this->maxRetries,
            'retry_delay' => $this->retryDelay,
            'max_failed' => $this->maxFailed,
            'metrics' => $this->metrics,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->scheduler = new SplPriorityQueue();
        $this->scheduler->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        $this->delayed = new SplPriorityQueue();
        $this->delayed->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
        // 重启后旧连接全部失效，worker 订阅信息不恢复
        $this->clients = [];
        $this->tasks = [];
        $this->failed = is_array($data['failed'] ?? null) ? $data['failed'] : [];
        $this->timeout = max(0, (int) ($data['timeout'] ?? 0));
        $this->maxQueue = max(0, (int) ($data['max_queue'] ?? 0));
        $this->maxRetries = max(0, (int) ($data['max_retries'] ?? 0));
        $this->retryDelay = max(0.0, (float) ($data['retry_delay'] ?? 0));
        $this->maxFailed = max(0, (int) ($data['max_failed'] ?? 1000));
        $this->metrics = array_map('intval', array_merge(
            $this->metrics,
            is_array($data['metrics'] ?? null) ? $data['metrics'] : []
        ));

        $queue = is_array($data['queue'] ?? null) ? $data['queue'] : [];
        foreach ($queue as $item) {
            if (! is_array($item) || ! is_array($item['task'] ?? null)) {
                continue;
            }
            // 重启后连接 id 已失效且可能被复用，发布者信息不再可靠
            $this->scheduler->insert([
                'task' => $item['task'],
                'id' => null,
                'attempts' => max(1, (int) ($item['attempts'] ?? 1)),
            ], (int) ($item['priority'] ?? self::priority($item['task'])));
        }

        $delayed = is_array($data['delayed'] ?? null) ? $data['delayed'] : [];
        foreach ($delayed as $item) {
            if (! is_array($item) || ! is_array($item['task'] ?? null)) {
                continue;
            }
            $this->delayed->insert([
                'task' => $item['task'],
                'id' => null,
                'attempts' => max(1, (int) ($item['attempts'] ?? 1)),
            ], -(float) ($item['available_at'] ?? microtime(true)));
        }

        // 停机时正在执行的任务重新入队，按至少一次语义重新执行
        $tasks = is_array($data['tasks'] ?? null) ? $data['tasks'] : [];
        foreach ($tasks as $record) {
            if (! is_array($record) || ! is_array($record['task'] ?? null)) {
                continue;
            }
            $this->scheduler->insert([
                'task' => $record['task'],
                'id' => null,
                'attempts' => max(1, (int) ($record['attempts'] ?? 1)),
            ], self::priority($record['task']));
        }
    }

    public function configure(array $options): void
    {
        $this->maxQueue = max(0, (int) ($options['max_queue'] ?? 0));
        $this->maxRetries = max(0, (int) ($options['max_retries'] ?? 0));
        $this->retryDelay = max(0.0, (float) ($options['retry_delay'] ?? 0));
        $this->maxFailed = max(0, (int) ($options['max_failed'] ?? 1000));
    }

    public function setTimeout(int $seconds): void
    {
        $this->timeout = max(0, $seconds);
    }

    public function publish(Task $task, ?int $id = null): bool
    {
        if ($this->isFull()) {
            ++$this->metrics['rejected'];
            return false;
        }

        $this->scheduler->insert(['task' => $task, 'id' => $id, 'attempts' => 1], $task->getPriority());
        ++$this->metrics['published'];

        return true;
    }

    public function publishRaw(array $payload, ?int $id = null): bool
    {
        if ($this->isFull()) {
            ++$this->metrics['rejected'];
            return false;
        }

        $this->scheduler->insert(['task' => $payload, 'id' => $id, 'attempts' => 1], self::priority($payload));
        ++$this->metrics['published'];

        return true;
    }

    public function requeue(array|Task $task, ?int $id = null, int $attempts = 1): bool
    {
        if ($this->isFull()) {
            ++$this->metrics['rejected'];
            return false;
        }

        $this->scheduler->insert([
            'task' => $task,
            'id' => $id,
            'attempts' => max(1, $attempts),
        ], $task instanceof Task ? $task->getPriority() : self::priority($task));

        return true;
    }

    /**
     * @return null|array{task: array<string, mixed>|Task, id: null|int, attempts: int}
     */
    public function pop(): ?array
    {
        return $this->scheduler->isEmpty() ? null : $this->scheduler->extract();
    }

    public function count(): int
    {
        return $this->scheduler->count();
    }

    public function isEmpty(): bool
    {
        return $this->scheduler->isEmpty();
    }

    /**
     * @param array<string, mixed>|Task $task
     */
    public function taskAssign(string $taskId, int $workerId, array|Task $task, ?int $publisherId, int $attempts = 1): bool
    {
        $this->tasks[$taskId] = [
            'task' => $task,
            'publisher' => $publisherId,
            'worker' => $workerId,
            'deadline' => $this->timeout > 0 ? microtime(true) + $this->timeout : null,
            'attempts' => max(1, $attempts),
        ];

        return true;
    }

    /**
     * @return null|array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int}
     */
    public function taskFinish(string $taskId, ?int $workerId = null): ?array
    {
        $record = $this->tasks[$taskId] ?? null;
        if ($record === null) {
            return null;
        }

        if ($workerId !== null && $record['worker'] !== $workerId) {
            return null;
        }

        unset($this->tasks[$taskId]);

        return $record;
    }

    /**
     * @return array<string, array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int}>
     */
    public function taskExpire(float $now): array
    {
        $expired = [];
        foreach ($this->tasks as $taskId => $record) {
            if ($record['deadline'] === null || $record['deadline'] > $now) {
                continue;
            }
            $expired[$taskId] = $record;
            unset($this->tasks[$taskId]);
            ++$this->metrics['expired'];
        }

        return $expired;
    }

    /**
     * @return array<string, array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int}>
     */
    public function taskClear(int $id): array
    {
        $cleared = [];
        foreach ($this->tasks as $taskId => $record) {
            if ($record['worker'] === $id || $record['publisher'] === $id) {
                $cleared[$taskId] = $record;
                unset($this->tasks[$taskId]);
            }
        }

        return $cleared;
    }

    /**
     * @param array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int} $record
     */
    public function taskRetry(array $record, string $error): bool
    {
        $attempts = max(1, $record['attempts']);
        if ($this->maxRetries > 0 && $attempts <= $this->maxRetries) {
            $record['attempts'] = $attempts + 1;
            $record['worker'] = null;
            $record['deadline'] = null;
            $this->requeueRecord($record);
            ++$this->metrics['retried'];
            return true;
        }

        $this->deadLetter($record, $error);
        return false;
    }

    public function promoteRetries(float $now): void
    {
        while (! $this->delayed->isEmpty()) {
            $item = $this->delayed->extract();
            if (-$item['priority'] > $now) {
                $this->delayed->insert($item['data'], $item['priority']);
                break;
            }

            $record = $item['data'];
            $task = $record['task'];
            $priority = $task instanceof Task ? $task->getPriority() : self::priority($task);
            $this->scheduler->insert($record, $priority);
        }
    }

    public function markCompleted(bool $success): void
    {
        ++$this->metrics[$success ? 'completed' : 'failed'];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function failed(): array
    {
        return $this->failed;
    }

    public function clearFailed(): void
    {
        $this->failed = [];
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(): array
    {
        return [
            'queued' => $this->scheduler->count(),
            'delayed' => $this->delayed->count(),
            'inflight' => count($this->tasks),
            'failed' => count($this->failed),
            'workers' => count($this->clients),
            'timeout' => $this->timeout,
            'max_queue' => $this->maxQueue,
            'max_retries' => $this->maxRetries,
            'retry_delay' => $this->retryDelay,
            'metrics' => $this->metrics,
        ];
    }

    public function subscribe(int $id, string $name, int $slots = 1): bool
    {
        $this->clients[$id] = [
            'name' => $name,
            'id' => $id,
            'status' => WorkerStatus::IDLE,
            'slots' => max(1, $slots),
            'inflight' => 0,
        ];
        return true;
    }

    public function getInfo(int $id, ?string $key = null): mixed
    {
        $info = $this->clients[$id] ?? null;
        if ($info === null) {
            return null;
        }

        return $key !== null ? ($info[$key] ?? null) : $info;
    }

    public function setInfo(int $id, string $key, mixed $value): bool
    {
        if (! isset($this->clients[$id])) {
            return false;
        }

        $this->clients[$id][$key] = $value;
        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function online(): array
    {
        return $this->clients;
    }

    public function leave(int $id): int
    {
        if (isset($this->clients[$id])) {
            unset($this->clients[$id]);
            return $id;
        }
        return -1;
    }

    /**
     * @param array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int} $record
     */
    protected function requeueRecord(array $record): void
    {
        $task = $record['task'];
        $item = [
            'task' => $task,
            'id' => $record['publisher'],
            'attempts' => $record['attempts'],
        ];

        if ($this->retryDelay > 0) {
            $this->delayed->insert($item, -(microtime(true) + $this->retryDelay));
            return;
        }

        $this->scheduler->insert($item, $task instanceof Task ? $task->getPriority() : self::priority($task));
    }

    /**
     * @param array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int} $record
     */
    protected function deadLetter(array $record, string $error): void
    {
        $payload = self::payload($record['task']);
        $taskId = (string) ($payload['id'] ?? '');
        if ($taskId === '') {
            return;
        }

        $this->failed[$taskId] = [
            'task' => $payload,
            'publisher' => $record['publisher'],
            'attempts' => $record['attempts'],
            'error' => $error,
            'failed_at' => microtime(true),
        ];
        ++$this->metrics['failed'];
        $this->trimFailed();
    }

    protected function trimFailed(): void
    {
        if ($this->maxFailed <= 0) {
            return;
        }

        while (count($this->failed) > $this->maxFailed) {
            foreach ($this->failed as $key => $_) {
                if (count($this->failed) <= $this->maxFailed) {
                    return;
                }
                unset($this->failed[$key]);
            }
        }
    }

    protected function isFull(): bool
    {
        return $this->maxQueue > 0 && ($this->scheduler->count() + $this->delayed->count()) >= $this->maxQueue;
    }

    /**
     * @param array<string, mixed>|Task $task
     * @return array<string, mixed>
     */
    protected static function payload(array|Task $task): array
    {
        return $task instanceof Task ? $task->jsonSerialize() : $task;
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function priority(array $payload): int
    {
        return (int) ($payload['priority'] ?? 1);
    }
}
