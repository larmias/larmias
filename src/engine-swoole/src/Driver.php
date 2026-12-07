<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Larmias\Engine\AbstractDriver;
use Larmias\Engine\Constants;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Swoole\Contracts\SchedulerInterface;
use Larmias\Engine\Swoole\Http\Server as HttpServer;
use Larmias\Engine\Swoole\Scheduler\Factory as SchedulerFactory;
use Larmias\Engine\Swoole\Tcp\Server as TcpServer;
use Larmias\Engine\Swoole\Udp\Server as UdpServer;
use Larmias\Engine\Swoole\WebSocket\Server as WebSocketServer;
use Larmias\Engine\Swoole\Contracts\WorkerInterface;
use Larmias\Engine\Swoole\Coroutine\Channel;
use RuntimeException;
use Throwable;
use function get_class;
use function Larmias\Support\throw_unless;

class Driver extends AbstractDriver
{
    /**
     * @param KernelInterface $kernel
     * @return void
     * @throws Throwable
     */
    public function run(KernelInterface $kernel): void
    {
        $scheduler = $this->makeScheduler();
        $workers = $kernel->getWorkers();

        foreach ($workers as $worker) {
            throw_unless($worker instanceof WorkerInterface, RuntimeException::class,
                get_class($worker) . ' worker not instanceof ' . WorkerInterface::class);
            /** @var WorkerInterface $worker */
            $scheduler->addWorker($worker);
        }

        $scheduler->start();
    }

    /**
     * @return SchedulerInterface
     */
    protected function makeScheduler(): SchedulerInterface
    {
        $mode = $this->settings[Constants::OPTION_MODE] ?? Constants::MODE_BASE;
        $scheduler = SchedulerFactory::make($mode);
        $scheduler->set($this->settings);
        return $scheduler;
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