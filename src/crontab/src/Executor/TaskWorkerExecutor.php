<?php

declare(strict_types=1);

namespace Larmias\Crontab\Executor;

use Larmias\Contracts\TaskExecutorInterface;
use Larmias\Crontab\Crontab;
use Larmias\Crontab\Executor;

class TaskWorkerExecutor extends Executor
{
    protected TaskExecutorInterface $taskExecutor;

    public function initialize(TaskExecutorInterface $taskExecutor): void
    {
        $this->taskExecutor = $taskExecutor;
    }

    public function execute(Crontab $crontab): void
    {
        $this->taskExecutor->execute([static::class, 'runTask'], [
            'data' => $crontab,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function runTask(array $data): void
    {
        $this->handle(Crontab::parse($data));
    }
}
