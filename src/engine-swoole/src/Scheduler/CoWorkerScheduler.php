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
use Throwable;

use function in_array;
use const SWOOLE_HOOK_ALL;

class CoWorkerScheduler extends AbstractScheduler
{
    /**
     * 当前进程内是否有正在运行的 worker 调度器
     * @var bool
     */
    protected static bool $active = false;

    /**
     * 调度器创建的 worker 主协程 id，停止时需让其自行排空
     * @var int[]
     */
    protected array $workerCoroutines = [];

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
            if (PHP_OS_FAMILY === 'Windows' && version_compare(swoole_version(), '6.3.1', '<=')) {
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
                $cid = Coroutine::create(function () use ($workerId, $worker) {
                    try {
                        $worker->workerStart($workerId);
                    } catch (Throwable $e) {
                        // workerStart 内部已打印异常
                        return;
                    }
                    try {
                        $worker->process();
                        $worker->workerStop();
                    } catch (Throwable $e) {
                        $worker->printException($e);
                    }
                });
                if ($cid > 0) {
                    $this->workerCoroutines[] = $cid;
                }
            }
        });

        static::$active = true;
        try {
            $scheduler->start();
        } finally {
            static::$active = false;
            // 调度器退出后清理遗留定时器，避免进程退出阶段残留的 Swoole Timer
            Timer::clearAll();
        }
    }

    /**
     * @param bool $force
     * @return void
     */
    public function stop(bool $force = true): void
    {
        if (!static::$active) {
            throw new RuntimeException('Cannot stop a worker-mode server from outside the process.');
        }

        ProcessManager::setRunning(false);
        Timer::clearAll();
        $currentId = Coroutine::getCid();
        foreach (Coroutine::listCoroutines() as $coroutine) {
            // worker 主协程通过 stopChannel 唤醒后自行排空并执行 workerStop
            if ($coroutine === $currentId || in_array($coroutine, $this->workerCoroutines, true)) {
                continue;
            }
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
