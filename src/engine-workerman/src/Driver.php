<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan;

use Larmias\Engine\AbstractDriver;
use Larmias\Engine\Constants;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\WorkerMan\Contracts\SchedulerInterface;
use Larmias\Engine\WorkerMan\Contracts\WorkerInterface;
use Larmias\Engine\WorkerMan\Coroutine\Channel;
use Larmias\Engine\WorkerMan\Scheduler\WorkerScheduler;
use Larmias\Engine\WorkerMan\Tcp\Server as TcpServer;
use Larmias\Engine\WorkerMan\Udp\Server as UdpServer;
use Larmias\Engine\WorkerMan\Http\Server as HttpServer;
use Larmias\Engine\WorkerMan\WebSocket\Server as WebSocketServer;
use Larmias\Engine\WorkerMan\Scheduler\Factory as SchedulerFactory;
use RuntimeException;
use function count;
use function current;
use function get_debug_type;
use function sprintf;

class Driver extends AbstractDriver
{
    /**
     * @param KernelInterface $kernel
     */
    public function run(KernelInterface $kernel): void
    {
        $scheduler = $this->makeScheduler();

        if ($scheduler instanceof WorkerScheduler) {
            $workers = $kernel->getWorkers();
            if ($workers === []) {
                throw new RuntimeException('No worker configured for MODE_WORKER.');
            }
            if (count($workers) > 1) {
                throw new RuntimeException(sprintf(
                    'MODE_WORKER only supports a single worker, got %d.',
                    count($workers)
                ));
            }
            $scheduler->addWorker($this->getMainWorker($workers));
        }

        $scheduler->start();
    }

    /**
     * @param array $workers
     * @return WorkerInterface
     */
    protected function getMainWorker(array $workers): WorkerInterface
    {
        $worker = current($workers);
        if (!$worker instanceof WorkerInterface) {
            // WorkerScheduler 顺序执行 worker->process()，只有 WORKER_PROCESS 类型能驱动事件循环
            throw new RuntimeException(sprintf(
                'MODE_WORKER only supports %s workers, got %s.',
                Process::class,
                get_debug_type($worker)
            ));
        }

        return $worker;
    }

    /**
     * @param bool $force
     * @return void
     */
    public function stop(bool $force = true): void
    {
        $this->makeScheduler()->stop($force);
    }

    /**
     * @param bool $force
     * @return void
     */
    public function reload(bool $force = true): void
    {
        $this->makeScheduler()->reload($force);
    }

    protected function makeScheduler(): SchedulerInterface
    {
        $mode = $this->settings['mode'] ?? Constants::MODE_BASE;
        $scheduler = SchedulerFactory::make($mode);
        $scheduler->setConfig($this->settings);
        return $scheduler;
    }

    /**
     * @return string|null
     */
    public function getTcpServerClass(): ?string
    {
        return TcpServer::class;
    }

    /**
     * @return string|null
     */
    public function getUdpServerClass(): ?string
    {
        return UdpServer::class;
    }

    /**
     * @return string|null
     */
    public function getHttpServerClass(): ?string
    {
        return HttpServer::class;
    }

    /**
     * @return string|null
     */
    public function getWebSocketServerClass(): ?string
    {
        return WebSocketServer::class;
    }

    /**
     * @return string|null
     */
    public function getProcessClass(): ?string
    {
        return Process::class;
    }

    /**
     * @return string|null
     */
    public function getEventLoopClass(): ?string
    {
        return EventLoop::class;
    }

    /**
     * @return string|null
     */
    public function getTimerClass(): ?string
    {
        return Timer::class;
    }

    /**
     * @return string|null
     */
    public function getSignalClass(): ?string
    {
        return SignalHandler::class;
    }

    /**
     * @return string|null
     */
    public function getContextClass(): ?string
    {
        return Context::class;
    }

    /**
     * @return string|null
     */
    public function getCoroutineClass(): ?string
    {
        return Coroutine::class;
    }

    /**
     * @return string|null
     */
    public function getChannelClass(): ?string
    {
        return Channel::class;
    }
}