<?php

declare(strict_types=1);

namespace LarmiasTest\Framework;

use Larmias\Context\ArrayContext;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Di\Container;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Coroutine\ChannelFactory;
use Larmias\Engine\Sync\Coroutine;
use Larmias\Engine\Sync\Driver as SyncDriver;
use Larmias\Engine\Sync\Timer;
use Larmias\Framework\Application;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class RuntimeFallbackTest extends TestCase
{
    private string $rootPath;

    protected function setUp(): void
    {
        $this->rootPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'larmias-fallback-' . bin2hex(random_bytes(4));
        mkdir($this->rootPath . DIRECTORY_SEPARATOR . 'config', 0775, true);
        file_put_contents($this->rootPath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php', "<?php\n\nreturn [];\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->rootPath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');
        @rmdir($this->rootPath . DIRECTORY_SEPARATOR . 'config');
        @rmdir($this->rootPath);
    }

    public function testNonEngineBootBindsSyncDriverRuntime(): void
    {
        $container = new Container();
        $app = new Application($container, $this->rootPath);
        $container->bind(ApplicationInterface::class, $app);
        $app->initialize();

        self::assertInstanceOf(Timer::class, $container->get(TimerInterface::class));
        self::assertInstanceOf(Coroutine::class, $container->get(CoroutineInterface::class));
        self::assertInstanceOf(ArrayContext::class, $container->get(ContextInterface::class));
        self::assertInstanceOf(ChannelFactory::class, $container->get(ChannelFactoryInterface::class));
        self::assertTrue(ChannelFactory::isSupport());
    }

    public function testSyncDriverExposesSyncRuntimeClasses(): void
    {
        $driver = new SyncDriver();
        self::assertSame(Timer::class, $driver->getTimerClass());
        self::assertSame(Coroutine::class, $driver->getCoroutineClass());
        self::assertSame(ArrayContext::class, $driver->getContextClass());
        self::assertSame(\Larmias\Engine\Sync\Channel::class, $driver->getChannelClass());
        self::assertNull($driver->getHttpServerClass());
        self::assertNull($driver->getEventLoopClass());

        $this->expectException(RuntimeException::class);
        $driver->run($this->createStub(KernelInterface::class));
    }

    public function testSyncTimerAndCoroutineBehaveSynchronously(): void
    {
        $timer = new Timer();
        self::assertSame(0, $timer->tick(1000, static function (): void {
        }));
        self::assertSame(0, $timer->after(1000, static function (): void {
        }));
        self::assertTrue($timer->del(1));
        self::assertTrue($timer->clear());

        $coroutine = new Coroutine();
        $executed = false;
        $callable = $coroutine->create(static function () use (&$executed): void {
            $executed = true;
        });
        self::assertTrue($executed);
        self::assertSame(0, $callable->getId());
        self::assertSame(0, $coroutine->id());
        self::assertFalse($coroutine->isCoroutine());
        self::assertFalse($coroutine->isFiber());

        $deferred = false;
        $coroutine->defer(static function () use (&$deferred): void {
            $deferred = true;
        });
        self::assertTrue($deferred);
    }

    public function testSyncChannelFactoryCreatesUsableQueueChannel(): void
    {
        $channel = (new \Larmias\Engine\Sync\ChannelFactory())->make(2);

        self::assertSame(2, $channel->capacity());
        self::assertTrue($channel->isEmpty());
        self::assertTrue($channel->push('a'));
        self::assertTrue($channel->push('b'));
        self::assertTrue($channel->isFull());
        self::assertFalse($channel->push('c'));
        self::assertSame('a', $channel->pop());
        self::assertSame('b', $channel->pop());
        self::assertFalse($channel->pop());
        self::assertTrue($channel->isTimeout());
        self::assertTrue($channel->close());
        self::assertTrue($channel->isClosing());
    }
}
