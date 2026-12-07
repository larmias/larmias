<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole;

use Larmias\Engine\Constants;
use Larmias\Engine\Contracts\EngineConfigInterface;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Contracts\WorkerConfigInterface;
use Larmias\Engine\Contracts\WorkerInterface as EngineWorkerInterface;
use Larmias\Engine\Swoole\Client\Http\ClientFactory as HttpClientFactory;
use Larmias\Engine\Swoole\Context;
use Larmias\Engine\Swoole\Coroutine;
use Larmias\Engine\Swoole\Coroutine\Channel;
use Larmias\Engine\Swoole\Driver;
use Larmias\Engine\Swoole\EventLoop;
use Larmias\Engine\Swoole\Http\Server as HttpServer;
use Larmias\Engine\Swoole\Process;
use Larmias\Engine\Swoole\SignalHandler;
use Larmias\Engine\Swoole\Tcp\Server as TcpServer;
use Larmias\Engine\Swoole\Timer;
use Larmias\Engine\Swoole\Udp\Server as UdpServer;
use Larmias\Engine\Swoole\WebSocket\Server as WebSocketServer;
use Larmias\Contracts\ContainerInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DriverTest extends TestCase
{
    public function testServerAndRuntimeClassMappings(): void
    {
        $driver = new Driver();

        self::assertSame(TcpServer::class, $driver->getTcpServerClass());
        self::assertSame(UdpServer::class, $driver->getUdpServerClass());
        self::assertSame(HttpServer::class, $driver->getHttpServerClass());
        self::assertSame(WebSocketServer::class, $driver->getWebSocketServerClass());
        self::assertSame(Process::class, $driver->getProcessClass());
        self::assertSame(EventLoop::class, $driver->getEventLoopClass());
        self::assertSame(Timer::class, $driver->getTimerClass());
        self::assertSame(SignalHandler::class, $driver->getSignalClass());
        self::assertSame(Context::class, $driver->getContextClass());
        self::assertSame(Coroutine::class, $driver->getCoroutineClass());
        self::assertSame(Channel::class, $driver->getChannelClass());
    }

    public function testSetSettingsMergesValues(): void
    {
        $driver = new Driver();
        $driver->setSettings([Constants::OPTION_MODE => Constants::MODE_BASE]);
        $driver->setSettings(['foo' => 'bar']);

        self::assertSame(Constants::MODE_BASE, $driver->getSettings(Constants::OPTION_MODE));
        self::assertSame('bar', $driver->getSettings('foo'));
    }

    public function testRunRequiresSwooleWorker(): void
    {
        $driver = new Driver();
        $driver->setSettings([Constants::OPTION_MODE => Constants::MODE_BASE]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('worker not instanceof ' . \Larmias\Engine\Swoole\Contracts\WorkerInterface::class);

        $driver->run(new KernelWithWorkers([new NonSwooleWorker()]));
    }
}

class KernelWithWorkers implements KernelInterface
{
    public function __construct(private readonly array $workers)
    {
    }

    public function getConfig(): EngineConfigInterface
    {
        throw new RuntimeException('not used');
    }

    public function setConfig(EngineConfigInterface $engineConfig): KernelInterface
    {
        throw new RuntimeException('not used');
    }

    public function addWorker(WorkerConfigInterface $workerConfig): KernelInterface
    {
        throw new RuntimeException('not used');
    }

    public function getWorkers(): array
    {
        return $this->workers;
    }

    public function getDriver(): \Larmias\Engine\Contracts\DriverInterface
    {
        throw new RuntimeException('not used');
    }

    public function setDriver(\Larmias\Engine\Contracts\DriverInterface|string $driver, ?array $settings = null): KernelInterface
    {
        throw new RuntimeException('not used');
    }

    public function run(): int
    {
        throw new RuntimeException('not used');
    }

    public function stop(bool $force = true): void
    {
        throw new RuntimeException('not used');
    }

    public function reload(bool $force = true): void
    {
        throw new RuntimeException('not used');
    }
}

class NonSwooleWorker implements EngineWorkerInterface
{
    public function run(int $workerId): void
    {
    }

    public function stop(): void
    {
    }

    public function hasListen(string $event): bool
    {
        return false;
    }

    public function trigger(string $event, array $args = []): void
    {
    }

    public function getContainer(): ContainerInterface
    {
        throw new RuntimeException('not used');
    }

    public function getKernel(): KernelInterface
    {
        throw new RuntimeException('not used');
    }

    public function getEngineConfig(): EngineConfigInterface
    {
        throw new RuntimeException('not used');
    }

    public function getWorkerConfig(): WorkerConfigInterface
    {
        throw new RuntimeException('not used');
    }

    public function getWorkerId(): int
    {
        return 0;
    }

    public function getName(): string
    {
        return 'non-swoole';
    }

    public function getSettings(?string $name, mixed $default = null): mixed
    {
        return $default;
    }
}
