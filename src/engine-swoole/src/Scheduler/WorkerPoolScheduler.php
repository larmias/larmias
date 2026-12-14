<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Scheduler;

use Larmias\Engine\Constants;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Swoole\Contracts\SchedulerInterface;
use Larmias\Engine\Swoole\Contracts\WorkerInterface;
use Larmias\Engine\Swoole\Process\Worker;
use Larmias\Engine\Swoole\Process\WorkerPool;
use RuntimeException;
use Throwable;
use function count;

class WorkerPoolScheduler extends AbstractScheduler
{
    /**
     * @param WorkerInterface[] $workers
     */
    public function __construct(protected array $workers = [])
    {
    }

    /**
     * @param WorkerInterface $worker
     * @return SchedulerInterface
     */
    public function addWorker(WorkerInterface $worker): SchedulerInterface
    {
        $workerNum = $worker->getWorkerNum();
        for ($i = 0; $i < $workerNum; $i++) {
            $this->workers[] = $worker;
        }
        return $this;
    }

    /**
     * @return void
     */
    public function start(): void
    {
        if (empty($this->workers)) {
            throw new RuntimeException('No enabled workers to start.');
        }
        $pool = $this->makeWorkerPool();
        $pool->on(Event::ON_WORKER_START, function (Worker $process) {
            $workerId = $process->getId();
            $worker = $this->workers[$workerId] ?? null;
            if ($worker) {
                $worker->workerStart($workerId);
                try {
                    $worker->process();
                    $worker->workerStop();
                } catch (Throwable $e) {
                    $worker->printException($e);
                    throw $e;
                }
            }
        });

        $pool->on(Event::ON_WORKER_SIGNAL, function (Worker $process, int $signalNo) {
            $workerId = $process->getId();
            $worker = $this->workers[$workerId] ?? null;
            if ($worker && method_exists($worker, 'trigger')) {
                $worker->trigger(Event::ON_WORKER_SIGNAL, [$signalNo]);
            }
        });

        $pool->start();
    }

    /**
     * @param bool $force
     * @return void
     */
    public function stop(bool $force = true): void
    {
        $this->makeWorkerPool()->stop();
    }

    /**
     * @param bool $force
     * @return void
     */
    public function reload(bool $force = true): void
    {
        $this->makeWorkerPool()->reload();
    }

    /**
     * @return WorkerPool
     */
    protected function makeWorkerPool(): WorkerPool
    {
        $pool = new WorkerPool();
        $pool->set([
            'log_debug' => $this->settings[Constants::OPTION_LOG_DEBUG] ?? false,
            'daemonize' => $this->settings[Constants::OPTION_DAEMONIZE] ?? false,
            'worker_num' => count($this->workers),
            'enable_coroutine' => $this->settings[Constants::OPTION_ENABLE_COROUTINE] ?? true,
            'max_wait_time' => $this->settings[Constants::OPTION_MAX_WAIT_TIME] ?? 3,
            'stop_wait_time' => $this->settings[Constants::OPTION_STOP_WAIT_TIME] ?? 3,
            'worker_auto_recover' => $this->settings[Constants::OPTION_WORKER_AUTO_RECOVER] ?? true,
            'pid_file' => $this->settings[Constants::OPTION_PID_FILE] ?? null,
            'log_file' => $this->settings[Constants::OPTION_LOG_FILE] ?? null,
        ]);
        return $pool;
    }
}