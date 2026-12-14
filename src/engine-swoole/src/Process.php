<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Swoole\Coroutine as SwooleCoroutine;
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
        $workerExit = $this->getSettings('worker_exit_condition')
            ?? fn() => $this->isInWorkerMode() && !$this->isWorkRunning();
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
    }

    public function isWorkRunning(): bool
    {
        $coroutineNum = (int)(SwooleCoroutine::stats()['coroutine_num'] ?? 0);
        $selfCoroutineNum = SwooleCoroutine::getCid() >= 0 ? 1 : 0;
        return $coroutineNum > $selfCoroutineNum || Timer::getActiveCount() > 0;
    }

    /**
     * @param Throwable $e
     * @return void
     * @throws Throwable
     */
    public function handleException(Throwable $e): void
    {
        $this->printException($e);
        if ($this->isInWorkerMode()) {
            return;
        }

        exit(Constants::EXIT_CODE_FAIL);
    }
}