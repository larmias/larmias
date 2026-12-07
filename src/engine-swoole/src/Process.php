<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Timer as SwooleTimer;
use Larmias\Engine\Constants\Event;
use Throwable;
use function Larmias\Support\value;

class Process extends Worker
{
    /**
     * @return void
     * @throws Throwable
     */
    public function process(): void
    {
        $workerExit = $this->getSettings('worker_exit_condition', fn() => $this->isInWorkerMode() && !$this->isWorkRunning());
        while (ProcessManager::isRunning()) {
            try {
                if ($this->hasListen(Event::ON_WORKER_HANDLE)) {
                    $this->trigger(Event::ON_WORKER_HANDLE, [$this]);
                }

                if (value($workerExit)) {
                    break;
                }

                $this->timespan();
            } catch (Throwable $e) {
                $this->handleException($e);
                break;
            }
        }

        ProcessManager::end();
    }

    public function isWorkRunning(): bool
    {
        return SwooleCoroutine::stats()['coroutine_num'] > 0 || SwooleTimer::stats()['num'] > 0;
    }

    /**
     * @param Throwable $e
     * @return void
     * @throws Throwable
     */
    public function handleException(Throwable $e): void
    {
        if ($this->isInWorkerMode()) {
            $this->printException($e);
            return;
        }

        parent::handleException($e);
    }
}