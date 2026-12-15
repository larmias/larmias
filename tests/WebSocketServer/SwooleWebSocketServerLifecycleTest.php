<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer;

use Larmias\Contracts\ContainerInterface;
use Larmias\Engine\Contracts\EngineConfigInterface;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Contracts\WorkerConfigInterface;
use LarmiasTest\WebSocketServer\Stub\TestableSwooleWebSocketServer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine;

use function extension_loaded;
use function sprintf;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SwooleWebSocketServerLifecycleTest extends TestCase
{
    public function testLifecycleCallbacksRunSeriallyAndPropagateExceptions(): void
    {
        $this->requireExtension('swoole');
        $server = $this->makeServer();
        $server->initWaiterForTest();
        $events = [];

        Coroutine\run(function () use ($server, &$events): void {
            $server->runLifecycleForTest(function () use (&$events): void {
                $events[] = 'open-start';
                Coroutine::sleep(0.001);
                $events[] = 'open-end';
            });
            $server->runLifecycleForTest(function () use (&$events): void {
                $events[] = 'message';
            });

            try {
                $server->runLifecycleForTest(function (): void {
                    throw new RuntimeException('boom');
                });
                self::fail('Expected exception from lifecycle callback');
            } catch (RuntimeException $e) {
                self::assertSame('boom', $e->getMessage());
            }

            $server->runLifecycleForTest(function () use (&$events): void {
                $events[] = 'close';
            });
        });

        self::assertSame(['open-start', 'open-end', 'message', 'close'], $events);
    }

    protected function makeServer(): TestableSwooleWebSocketServer
    {
        $container = $this->createMock(ContainerInterface::class);
        $engineConfig = $this->createMock(EngineConfigInterface::class);
        $engineConfig->method('getCallbacks')->willReturn([]);
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getConfig')->willReturn($engineConfig);

        $workerConfig = $this->createMock(WorkerConfigInterface::class);
        $workerConfig->method('getSettings')->willReturn([]);
        $workerConfig->method('getCallbacks')->willReturn([]);

        return new TestableSwooleWebSocketServer($container, $kernel, $workerConfig);
    }

    protected function requireExtension(string $extension): void
    {
        if (! extension_loaded($extension)) {
            $this->markTestSkipped(sprintf('Extension "%s" is required.', $extension));
        }
    }
}
