<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Larmias\Client\Providers\ClientServiceProvider;
use Larmias\Client\Runtime;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TimerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * ClientServiceProvider 运行时注入时机与幂等性测试。
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ClientServiceProviderTest extends TestCase
{
    protected function setUp(): void
    {
        $this->resetRuntime();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->resetRuntime();
        parent::tearDown();
    }

    public function testRegisterDoesNotTouchRuntimeAndBootHandlesMissingServices(): void
    {
        $container = $this->makeContainer([]);
        $provider = new ClientServiceProvider($container);

        $provider->register();
        $provider->boot();

        self::assertNull(Runtime::getTimer());
        self::assertNull(Runtime::getEventLoop());
        self::assertNull(Runtime::getCoroutine());
    }

    public function testBootInjectsAvailableRuntimeServices(): void
    {
        $timer = $this->createMock(TimerInterface::class);
        $loop = $this->createMock(EventLoopInterface::class);
        $coroutine = $this->createMock(CoroutineInterface::class);
        $provider = new ClientServiceProvider($this->makeContainer([
            TimerInterface::class => $timer,
            EventLoopInterface::class => $loop,
            CoroutineInterface::class => $coroutine,
        ]));

        $provider->register();
        self::assertNull(Runtime::getTimer(), 'register() 只注册绑定，不能提前修改全局 Runtime');
        self::assertNull(Runtime::getEventLoop());
        self::assertNull(Runtime::getCoroutine());

        $provider->boot();
        self::assertSame($timer, Runtime::getTimer());
        self::assertSame($loop, Runtime::getEventLoop());
        self::assertSame($coroutine, Runtime::getCoroutine());
    }

    public function testBootIsRepeatableAfterRuntimeResetAndPartialServices(): void
    {
        $timer = $this->createMock(TimerInterface::class);
        $provider = new ClientServiceProvider($this->makeContainer([TimerInterface::class => $timer]));

        $provider->boot();
        self::assertSame($timer, Runtime::getTimer());
        self::assertNull(Runtime::getEventLoop());
        self::assertNull(Runtime::getCoroutine());

        $this->resetRuntime();
        self::assertNull(Runtime::getTimer());
        $provider->boot();
        self::assertSame($timer, Runtime::getTimer(), '重新初始化后应重新注入可用服务');

        $provider->boot();
        self::assertSame($timer, Runtime::getTimer());
    }

    /**
     * @param array<string, object> $services
     */
    private function makeContainer(array $services): ContainerInterface
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturnCallback(
            static fn (string $id): bool => array_key_exists($id, $services)
        );
        $container->method('get')->willReturnCallback(
            static function (string $id) use ($services): mixed {
                if ($id === ConfigInterface::class) {
                    return \PHPUnit\Framework\TestCase::createStub(ConfigInterface::class);
                }
                return $services[$id] ?? null;
            }
        );

        return $container;
    }

    private function resetRuntime(): void
    {
        Runtime::setTimer(null);
        Runtime::setEventLoop(null);
        Runtime::setCoroutine(null);
    }
}
