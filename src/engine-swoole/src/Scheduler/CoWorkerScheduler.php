<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Scheduler;

use Larmias\Engine\Swoole\Contracts\SchedulerInterface;
use Larmias\Engine\Swoole\Contracts\WorkerInterface;
use Larmias\Engine\Swoole\ProcessManager;
use RuntimeException;
use Swoole\Coroutine\Scheduler;
use Swoole\Coroutine;
use Swoole\Timer;
use const SWOOLE_HOOK_ALL;

class CoWorkerScheduler extends AbstractScheduler
{
    /**
     * @param WorkerInterface[] $workers
     */
    public function __construct(protected array $workers = [])
    {
    }

    public function addWorker(WorkerInterface $worker): SchedulerInterface
    {
        $this->workers[] = $worker;
        return $this;
    }

    public function start(): void
    {
        $hooks = $this->settings['swoole_hook_flags'] ?? null;
        if ($hooks === null) {
            $hooks = SWOOLE_HOOK_ALL;
            // The 6.3.0 Windows file hook fails to open directories with FilesystemIterator.
            if (PHP_OS_FAMILY === 'Windows' && version_compare(SWOOLE_VERSION, '6.3.1', '<=')) {
                $hooks &= ~SWOOLE_HOOK_FILE;
            }
        }
        $scheduler = new Scheduler();
        $scheduler->set([
            'hook_flags' => $hooks,
            'exit_condition' => function () {
                $coroutineNum = Coroutine::stats()['coroutine_num'] ?? 0;
                return $coroutineNum == 0;
            },
        ]);

        $scheduler->add(function () {
            foreach ($this->workers as $workerId => $worker) {
                Coroutine::create(function () use ($workerId, $worker) {
                    $worker->workerStart($workerId);
                    $worker->process();
                    $worker->workerStop();
                });
            }
        });

        $scheduler->start();
    }

    /**
     * @param bool $force
     * @return void
     */
    public function stop(bool $force = true): void
    {
        ProcessManager::setRunning(false);
        Timer::clearAll();
        foreach (Coroutine::listCoroutines() as $coroutine) {
            Coroutine::cancel($coroutine);
        }
    }

    /**
     * @param bool $force
     * @return void
     */
    public function reload(bool $force = true): void
    {
        throw new RuntimeException('Cannot support reloading.');
    }
}