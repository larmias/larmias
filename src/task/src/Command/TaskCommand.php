<?php

declare(strict_types=1);

namespace Larmias\Task\Command;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Tcp\ConnectionInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\SharedMemory\Command\Command;
use Larmias\SharedMemory\ConnectionManager;
use Larmias\SharedMemory\Exceptions\CommandException;
use Larmias\SharedMemory\Message\Result;
use Larmias\Task\Contracts\TaskStoreInterface;
use Larmias\Task\Enum\WorkerStatus;
use Larmias\Task\StoreManager;
use Larmias\Task\Task;
use Throwable;

use function array_is_list;
use function array_key_exists;
use function array_map;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_scalar;
use function is_string;
use function Larmias\Support\println;
use function max;
use function microtime;
use function sprintf;

class TaskCommand extends Command
{
    /**
     * @var string
     */
    public const COMMAND_NAME = 'task';

    /**
     * 允许远程调用的动作.
     * @var string[]
     */
    protected array $actions = ['publish', 'subscribe', 'finish', 'getInfo', 'setInfo', 'online', 'stats', 'failed', 'clearFailed', 'leave'];

    protected TaskStoreInterface $taskStore;

    protected bool $allowClosure = true;

    /**
     * @throws Throwable
     */
    public function initialize(): void
    {
        $this->taskStore = StoreManager::task();
        /** @var ConfigInterface $config */
        $config = $this->container->get(ConfigInterface::class);
        $this->taskStore->configure([
            'max_queue' => (int) $config->get('task.max_queue', 0),
            'max_retries' => (int) $config->get('task.max_retries', 0),
            'retry_delay' => (float) $config->get('task.retry_delay', 0),
            'max_failed' => (int) $config->get('task.max_failed', 1000),
        ]);
        $this->taskStore->setTimeout((int) $config->get('task.task_timeout', 0));
        $this->allowClosure = (bool) $config->get('task.allow_closure', true);
    }

    /**
     * @throws Throwable
     */
    public static function onTick(WorkerInterface $worker): void
    {
        foreach (StoreManager::tasks() as $taskStore) {
            self::dispatchTasks($taskStore);
            self::expireTasks($taskStore);
        }
    }

    /**
     * @throws Throwable
     */
    public static function onClose(ConnectionInterface $connection): void
    {
        $id = $connection->getId();
        $taskStore = StoreManager::task();
        foreach ($taskStore->taskClear($id) as $taskId => $record) {
            if ($record['worker'] !== $id) {
                continue;
            }
            $error = 'Worker disconnected';
            if (! $taskStore->taskRetry($record, $error)) {
                self::notifyFailure($taskId, $record, $error);
            }
        }
        $taskStore->leave($id);
    }

    /**
     * @throws Throwable
     */
    public function publish(): Result
    {
        $payload = $this->validatePayload($this->command->args[0] ?? null);

        if (! $this->taskStore->publishRaw($payload, $this->getConnection()->getId())) {
            throw new CommandException('Task queue is full');
        }

        // 正常发布不回包，减少每个任务的往返帧
        return new Result([
            'type' => __FUNCTION__,
            'task_id' => (string) $payload['id'],
        ], true, null, true);
    }

    /**
     * @return array<string, mixed>
     * @throws Throwable
     */
    public function subscribe(): array
    {
        $name = $this->command->args[0] ?? null;
        if (! is_string($name) || $name === '') {
            throw new CommandException('task:subscribe requires a worker name');
        }

        $slots = $this->command->args[1] ?? null;
        if (! is_scalar($slots) || (int) $slots < 1) {
            throw new CommandException('task:subscribe requires slots >= 1');
        }
        $slots = (int) $slots;

        $this->taskStore->subscribe($this->getConnection()->getId(), $name, $slots);

        return [
            'type' => __FUNCTION__,
            'name' => $name,
            'slots' => $slots,
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws Throwable
     */
    public function finish(): array
    {
        $args = $this->command->args;
        $taskId = isset($args[0]) && is_scalar($args[0]) ? (string) $args[0] : '';
        if ($taskId === '') {
            throw new CommandException('task:finish requires a task id');
        }

        if (! isset($args[1]) || ! is_scalar($args[1])) {
            throw new CommandException('task:finish requires success flag');
        }
        $success = (bool) $args[1];
        $result = $args[2] ?? null;
        $error = isset($args[3]) && is_string($args[3]) ? $args[3] : null;

        $workerId = $this->getConnection()->getId();
        $record = $this->taskStore->taskFinish($taskId, $workerId);

        if ($record !== null) {
            // 只有确实完成了归属本 worker 的任务才扣减 inflight，
            // 重复/迟到的 finish 不应让忙碌 worker 提前回到空闲状态
            self::releaseWorker($this->taskStore, $workerId);
            $this->taskStore->markCompleted($success);
            self::notifyPublisher($taskId, $record['publisher'], $success, $result, $error);
        }

        return [
            'type' => __FUNCTION__,
            'success' => $success,
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws Throwable
     */
    public function getInfo(): array
    {
        $key = $this->command->args[0] ?? null;
        if ($key !== null && ! is_string($key)) {
            throw new CommandException('task:getInfo key must be a string');
        }

        $value = $this->taskStore->getInfo($this->getConnection()->getId(), $key);

        return [
            'type' => __FUNCTION__,
            'key' => $key,
            'value' => $value,
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws Throwable
     */
    public function setInfo(): array
    {
        $key = $this->command->args[0] ?? null;
        if (! is_string($key) || $key === '') {
            throw new CommandException('task:setInfo key must be a non-empty string');
        }

        $this->taskStore->setInfo($this->getConnection()->getId(), $key, $this->command->args[1] ?? null);

        return [
            'type' => __FUNCTION__,
            'key' => $key,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function online(): array
    {
        return [
            'type' => __FUNCTION__,
            'online' => $this->taskStore->online(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(): array
    {
        return [
            'type' => __FUNCTION__,
            'stats' => $this->taskStore->stats(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function failed(): array
    {
        return [
            'type' => __FUNCTION__,
            'failed' => $this->taskStore->failed(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function clearFailed(): array
    {
        $this->taskStore->clearFailed();

        return [
            'type' => __FUNCTION__,
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws Throwable
     */
    public function leave(): array
    {
        $this->taskStore->leave($this->getConnection()->getId());

        return [
            'type' => __FUNCTION__,
        ];
    }

    /**
     * @throws Throwable
     */
    protected static function dispatchTasks(TaskStoreInterface $taskStore): void
    {
        $taskStore->promoteRetries(microtime(true));

        while (! $taskStore->isEmpty()) {
            $dispatched = false;
            foreach ($taskStore->online() as $id => $info) {
                if (! isset($info['name'], $info['status']) || $info['status'] !== WorkerStatus::IDLE) {
                    continue;
                }

                $free = max(1, (int) ($info['slots'] ?? 1)) - max(0, (int) ($info['inflight'] ?? 0));
                if ($free <= 0) {
                    continue;
                }

                $connection = ConnectionManager::get($id);
                if (! $connection) {
                    $taskStore->leave($id);
                    continue;
                }

                $batch = self::collectBatch($taskStore, $free);
                if ($batch === []) {
                    return;
                }

                $payload = Result::build([
                    'type' => 'message',
                    'name' => (string) $info['name'],
                    'tasks' => array_map(static fn (array $item): array|Task => $item['task'], $batch),
                ]);

                if ($connection->send($payload) === false) {
                    // 投递失败：任务回到队列（保留尝试次数），worker 保持空闲，下个 tick 重试
                    foreach ($batch as $item) {
                        if (! self::requeue($taskStore, $item['task'], $item['publisher'], $item['attempts'])) {
                            println(sprintf('[task] requeue task %s failed: queue is full', $item['id']));
                        }
                    }
                    return;
                }

                foreach ($batch as $item) {
                    $taskStore->taskAssign($item['id'], $id, $item['task'], $item['publisher'], $item['attempts']);
                }
                $taskStore->setInfo($id, 'inflight', (int) ($info['inflight'] ?? 0) + count($batch));
                $taskStore->setInfo($id, 'status', WorkerStatus::RUNNING);
                $dispatched = true;
                break;
            }

            if (! $dispatched) {
                return;
            }
        }
    }

    /**
     * @return array<int, array{id: string, task: array<string, mixed>|Task, publisher: null|int, attempts: int}>
     */
    protected static function collectBatch(TaskStoreInterface $taskStore, int $limit): array
    {
        $batch = [];
        for ($i = 0; $i < $limit; ++$i) {
            $data = $taskStore->pop();
            if ($data === null) {
                break;
            }

            $taskId = self::taskId($data['task']);
            if ($taskId === '') {
                // 无 id 的任务无法追踪完成状态，丢弃时留下可观测记录
                println('[task] dropped task without id');
                continue;
            }

            $batch[] = [
                'id' => $taskId,
                'task' => $data['task'],
                'publisher' => $data['id'],
                'attempts' => $data['attempts'],
            ];
        }

        return $batch;
    }

    /**
     * @throws Throwable
     */
    protected static function expireTasks(TaskStoreInterface $taskStore): void
    {
        foreach ($taskStore->taskExpire(microtime(true)) as $taskId => $record) {
            $error = 'Task execution timed out';
            if (! $taskStore->taskRetry($record, $error)) {
                self::notifyFailure($taskId, $record, $error);
            }

            $workerId = $record['worker'];
            if ($workerId !== null) {
                $taskStore->setInfo($workerId, 'status', WorkerStatus::STOP);
            }
        }
    }

    /**
     * @param array<array-key, mixed>|Task $task
     */
    protected static function requeue(TaskStoreInterface $taskStore, array|Task $task, ?int $publisherId, int $attempts = 1): bool
    {
        return $taskStore->requeue($task, $publisherId, $attempts);
    }

    /**
     * @param array<array-key, mixed>|Task $task
     */
    protected static function taskId(array|Task $task): string
    {
        return $task instanceof Task ? $task->getId() : (string) ($task['id'] ?? '');
    }

    /**
     * @param array{task: array<string, mixed>|Task, publisher: null|int, worker: null|int, deadline: null|float, attempts: int} $record
     * @throws Throwable
     */
    protected static function notifyFailure(string $taskId, array $record, string $error): void
    {
        self::notifyPublisher($taskId, $record['publisher'], false, null, $error);
    }

    /**
     * @throws Throwable
     */
    protected static function notifyPublisher(string $taskId, ?int $publisherId, bool $success, mixed $result, ?string $error): void
    {
        if ($publisherId === null || ! ConnectionManager::has($publisherId)) {
            return;
        }

        ConnectionManager::get($publisherId)?->send(Result::build([
            'type' => 'finish',
            'task_id' => $taskId,
            'success' => $success,
            'result' => $result,
            'error' => $error,
        ]));
    }

    protected static function releaseWorker(TaskStoreInterface $taskStore, int $workerId): void
    {
        $info = $taskStore->getInfo($workerId);
        if (! is_array($info)) {
            return;
        }

        $inflight = max(0, (int) ($info['inflight'] ?? 0) - 1);
        $taskStore->setInfo($workerId, 'inflight', $inflight);
        if ($inflight === 0) {
            $taskStore->setInfo($workerId, 'status', WorkerStatus::IDLE);
        }
    }

    /**
     * 只做结构校验，不在调度端反序列化闭包.
     * @return array<string, mixed>
     * @throws Throwable
     */
    protected function validatePayload(mixed $data): array
    {
        if (! is_array($data)) {
            throw new CommandException('task:publish requires a task payload array');
        }

        if (! isset($data['id']) || ! is_string($data['id']) || $data['id'] === '') {
            throw new CommandException('task:publish requires a non-empty task id');
        }

        if (! array_key_exists('handler', $data) || ! is_array($data['handler'])
            || ! array_key_exists('type', $data['handler']) || ! array_key_exists('handler', $data['handler'])) {
            throw new CommandException('Task handler payload is malformed');
        }

        $type = $data['handler']['type'];
        $handler = $data['handler']['handler'];
        if (! in_array($type, ['string', 'mixed', 'closure'], true)) {
            throw new CommandException('Unsupported task handler type');
        }
        if ($type === 'closure') {
            if (! $this->allowClosure) {
                throw new CommandException('Closure task handlers are disabled');
            }
            if (! is_string($handler)) {
                throw new CommandException('Invalid serialized closure payload');
            }
        } elseif (! is_string($handler) && ! is_array($handler)) {
            throw new CommandException('Invalid task handler payload');
        } elseif (is_array($handler)
            && (! array_is_list($handler) || count($handler) !== 2 || ! is_string($handler[0] ?? null) || ! is_string($handler[1] ?? null))) {
            throw new CommandException('Task handler array must be [class, method]');
        }

        if (! array_key_exists('args', $data) || ! is_array($data['args'])) {
            throw new CommandException('Task args must be an array');
        }

        if (! array_key_exists('priority', $data) || ! is_int($data['priority'])) {
            throw new CommandException('Task priority must be an integer');
        }

        return $data;
    }
}
