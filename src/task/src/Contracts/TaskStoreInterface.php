<?php

declare(strict_types=1);

namespace Larmias\Task\Contracts;

use Larmias\Task\Task;

interface TaskStoreInterface
{
    /**
     * @param array<string, mixed> $options
     */
    public function configure(array $options): void;

    public function setTimeout(int $seconds): void;

    public function publish(Task $task, ?int $id = null): bool;

    /**
     * 直接投递原始任务载荷，避免调度端反序列化闭包.
     * @param array<string, mixed> $payload
     */
    public function publishRaw(array $payload, ?int $id = null): bool;

    /**
     * 任务重新入队（保留尝试次数，不计入发布指标）.
     * @param array<string, mixed>|Task $task
     */
    public function requeue(array|Task $task, ?int $id = null, int $attempts = 1): bool;

    /**
     * @return null|array{task: array<string, mixed>|Task, id: null|int, attempts: int}
     */
    public function pop(): ?array;

    public function count(): int;

    public function isEmpty(): bool;

    /**
     * @param array<string, mixed>|Task $task
     */
    public function taskAssign(string $taskId, int $workerId, array|Task $task, ?int $publisherId, int $attempts = 1): bool;

    /**
     * @return null|array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int}
     */
    public function taskFinish(string $taskId, ?int $workerId = null): ?array;

    /**
     * @return array<string, array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int}>
     */
    public function taskExpire(float $now): array;

    /**
     * @return array<string, array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int}>
     */
    public function taskClear(int $id): array;

    /**
     * 任务失败后按重试策略重新入队，达到上限时进入死信.
     * @param array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int} $record
     * @return bool 是否已重新入队
     */
    public function taskRetry(array $record, string $error): bool;

    public function promoteRetries(float $now): void;

    public function markCompleted(bool $success): void;

    /**
     * @return array<string, array<string, mixed>>
     */
    public function failed(): array;

    public function clearFailed(): void;

    /**
     * @return array<string, mixed>
     */
    public function stats(): array;

    public function subscribe(int $id, string $name, int $slots = 1): bool;

    public function getInfo(int $id, ?string $key = null): mixed;

    public function setInfo(int $id, string $key, mixed $value): bool;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function online(): array;

    public function leave(int $id): int;
}
