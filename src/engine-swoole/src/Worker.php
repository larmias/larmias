<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Larmias\Contracts\Client\Http\ClientFactoryInterface as HttpClientFactoryInterface;
use Larmias\Engine\Swoole\Client\Http\ClientFactory as HttpClientFactory;
use Larmias\Engine\Swoole\Contracts\WorkerInterface;
use Larmias\Engine\Swoole\Concerns\HasWaiter;
use Larmias\Engine\Worker as BaseWorker;
use Larmias\Engine\Constants;
use Swoole\Process as SwooleProcess;
use Swoole\Coroutine;
use Throwable;
use Closure;
use function Larmias\Support\format_exception;
use function Larmias\Support\println;
use const SIGTERM;

abstract class Worker extends BaseWorker implements WorkerInterface
{
    use HasWaiter;

    /**
     * @var bool
     */
    protected bool $initializedBind = false;

    /**
     * @var bool
     */
    protected bool $initializedReset = false;

    /**
     * @param int $workerId
     * @return void
     * @throws Throwable
     */
    public function workerStart(int $workerId): void
    {
        try {
            $this->run($workerId);
        } catch (Throwable $e) {
            $this->printException($e);
            throw $e;
        }
    }

    /**
     * @return void
     */
    public function workerStop(): void
    {
        try {
            $this->stop();
        } catch (Throwable $e) {
            $this->printException($e);
        }
    }

    /**
     * @return void
     * @throws Throwable
     */
    protected function bind(): void
    {
        if ($this->initializedBind) {
            return;
        }
        $this->initializedBind = true;
        parent::bind();
        $this->container->bindIf([
            HttpClientFactoryInterface::class => HttpClientFactory::class,
        ]);
    }

    /**
     * @return void
     */
    protected function reset(): void
    {
        if ($this->initializedReset) {
            return;
        }
        $this->initializedReset = true;
        parent::reset();
    }

    /**
     * @return string
     */
    public function getName(): string
    {
        return $this->getWorkerConfig()->getName();
    }

    /**
     * @return int
     */
    public function getWorkerNum(): int
    {
        return max(1, (int)$this->getSettings('worker_num', 1));
    }

    /**
     * @return int
     */
    public function getType(): int
    {
        return $this->getWorkerConfig()->getType();
    }

    /**
     * 等待运行结束
     * @param Closure|null $callback
     * @return void
     */
    public function wait(?Closure $callback = null): void
    {
        if (Coroutine::getCid() < 0) {
            while (ProcessManager::isRunning()) {
                $this->timespan();
            }
        } else {
            ProcessManager::stopChannel()->pop();
        }

        if ($callback) {
            call_user_func($callback);
        }
        if (isset($this->waiter)) {
            $this->waiter->wait(fn() => $this->waiter->done());
        }
    }

    /**
     * @return bool
     */
    public function isInWorkerMode(): bool
    {
        $mode = $this->getSettings()['mode'] ?? Constants::MODE_BASE;
        return $mode == Constants::MODE_WORKER;
    }

    /**
     * @return void
     */
    public function timespan(): void
    {
        $time = (int)$this->getSettings(Constants::OPTION_PROCESS_TICK_INTERVAL, 1);
        $time = max(1, $time);
        usleep($time * 1000);
    }

    /**
     * @param Throwable $e
     * @return void
     */
    public function printException(Throwable $e): void
    {
        println(format_exception($e));
    }

    /**
     * @param Throwable $e
     * @return void
     */
    public function handleException(Throwable $e): void
    {
        $this->printException($e);
        if (function_exists('posix_getppid')) {
            SwooleProcess::kill(posix_getppid(), SIGTERM);
        }
    }
}