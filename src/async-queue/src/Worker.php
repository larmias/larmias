<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue;

use Larmias\AsyncQueue\Contracts\PollingDriverInterface;
use Larmias\AsyncQueue\Contracts\QueueDriverInterface;
use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\AsyncQueue\Contracts\WorkerInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\TimerInterface;

class Worker implements WorkerInterface
{
    protected bool $running = false;

    protected ?int $timerId = null;

    public function __construct(
        protected ContainerInterface $container,
        protected QueueInterface   $queue,
        protected ContextInterface $context,
        protected TimerInterface   $timer,
    )
    {
    }

    public function run(?string $name = null, ?string $queue = null): void
    {
        $driver = $this->queue->driver($name);

        // 重复调用时先释放上一个定时器，否则旧定时器会一直空转且无法通过 stop() 回收
        if ($this->timerId !== null) {
            $this->timer->del($this->timerId);
            $this->timerId = null;
        }

        $this->running = true;

        try {
            $this->startConsuming($driver, $queue);
        } catch (\Throwable $e) {
            $this->stop();
            throw $e;
        }
    }

    private function startConsuming(QueueDriverInterface $driver, ?string $queue): void
    {
        if ($this->isTrueAsync()) {
            while ($this->isRunning()) {
                $driver->consumer($queue);
            }
            return;
        }

        if ($driver instanceof PollingDriverInterface) {
            $this->schedulePoll($driver, $queue, TimerInterface::MILLISECOND);
            return;
        }

        // 第三方驱动继续通过 consumer() 接收任务。
        $this->timerId = $this->timer->tick(TimerInterface::SECOND, function () use ($driver, $queue) {
            if ($this->running) {
                $driver->consumer($queue);
            }
        });
    }

    private function schedulePoll(PollingDriverInterface $driver, ?string $queue, int $delay): void
    {
        $this->timerId = $this->timer->after($delay, function () use ($driver, $queue): void {
            $this->timerId = null;
            $delay = TimerInterface::MILLISECOND;
            try {
                for ($i = 0; $i < 64 && $this->running && $this->timerId === null; ++$i) {
                    if (!$driver->consumeAvailable($queue)) {
                        $delay = TimerInterface::SECOND;
                        break;
                    }
                }
            } catch (\Throwable $e) {
                $delay = TimerInterface::SECOND;
                throw $e;
            } finally {
                if ($this->running && $this->timerId === null) {
                    $this->schedulePoll($driver, $queue, $delay);
                }
            }
        });
    }

    /**
     * 停止消费者。
     */
    public function stop(): void
    {
        $this->running = false;
        if ($this->timerId !== null) {
            $this->timer->del($this->timerId);
            $this->timerId = null;
        }
    }

    /**
     * @return bool
     */
    public function isRunning(): bool
    {
        return $this->running;
    }

    protected function isTrueAsync(): bool
    {
        return $this->context->inCoroutine() && !$this->context->inFiber();
    }
}
