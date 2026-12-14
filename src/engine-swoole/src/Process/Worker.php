<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Process;

use Larmias\Contracts\SignalHandlerInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Swoole\Process\Timer\AlarmTimer;
use Larmias\Engine\Swoole\Process\Worker\Worker as BaseWorker;
use Larmias\Engine\Swoole\Process\Signal\PcntlSignalHandler;
use Larmias\Contracts\TimerInterface;
use Larmias\Engine\Swoole\ProcessManager;
use Larmias\Engine\Swoole\SignalHandler;
use Larmias\Engine\Swoole\Constants;
use Larmias\Engine\Swoole\Timer;
use Swoole\Coroutine;
use Swoole\Runtime;
use Throwable;

class Worker extends BaseWorker
{
    /**
     * @var array
     */
    protected array $workerConfig = [];

    /**
     * @var int
     */
    protected int $maxWaitTime = 0;

    /**
     * @var bool
     */
    protected bool $enableCoroutine;

    /**
     * @var TimerInterface
     */
    protected TimerInterface $timer;

    /**
     * 启动进程
     * @return void
     */
    public function process(): void
    {
        $this->workerConfig = $this->workerPool->getWorkerConfig($this->id);
        $this->enableCoroutine = $this->workerConfig['enable_coroutine'];
        $this->maxWaitTime = $this->workerConfig['max_wait_time'];
        if ($this->enableCoroutine) {
            Runtime::enableCoroutine();
        }
        $signalHandler = $this->enableCoroutine ? new SignalHandler() : new PcntlSignalHandler();
        try {
            // 定时器/信号初始化失败也按启动失败处理，避免被 master 无限拉起
            $this->timer = $this->enableCoroutine ? new Timer() : new AlarmTimer($signalHandler);
            $this->registerSignalHandler($signalHandler);
            $this->workerPool->trigger(Event::ON_WORKER_START, $this);
        } catch (Throwable $e) {
            // 启动失败（端口占用、绑定失败等）交由 master 判定，不自动拉起
            $this->workerPool->log('Worker#%d startup failed, exit with code %d', $this->id, Constants::EXIT_CODE_STARTUP_FAIL);
            $this->exit(Constants::EXIT_CODE_STARTUP_FAIL);
            return;
        }
        $this->timer->clear();
    }


    /**
     * @param SignalHandlerInterface $signalHandler
     * @return self
     */
    protected function registerSignalHandler(SignalHandlerInterface $signalHandler): self
    {
        SignalManager::setSignalHandler($signalHandler);
        SignalManager::offAll();
        SignalManager::on([SIGUSR1, SIGTERM, SIGQUIT, SIGHUP, SIGTSTP], function (int $signalNo) {
            $this->workerPool->trigger(Event::ON_WORKER_SIGNAL, $this, $signalNo);
            $this->handleSignal($signalNo);
        });
        SignalManager::on([SIGINT], fn() => null);
        return $this;
    }

    /**
     * 信号处理
     * @param int $signalNo
     * @return void
     */
    protected function handleSignal(int $signalNo): void
    {
        $this->workerPool->log('Worker#%d receiving signal,signal = %d', $this->id, $signalNo);

        ProcessManager::setRunning(false);

        $callback = function () {
            $this->workerPool->log('Worker#%d exit timeout, forced exit', $this->id);
            $currentId = Coroutine::getCid();
            foreach (Coroutine::listCoroutines() as $coroutine) {
                if ($coroutine === $currentId) {
                    continue;
                }
                Coroutine::cancel($coroutine);
            }
            $this->exit(Constants::EXIT_CODE_FAIL);
        };

        $waitTime = $this->maxWaitTime * 1000;
        $this->timer->after($waitTime > 0 ? $waitTime : 2000, $callback);
    }
}