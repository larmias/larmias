<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Larmias\Client\Proxy\TcpClient as TcpClientProxy;
use Larmias\Client\Runtime;
use Larmias\Codec\Protocol\FrameProtocol;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Testing\Traits\StartsLocalServer;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

use function extension_loaded;

/**
 * 异步连接池的真实协程端到端：多个协程并发请求不能串号。
 * 需要 swoole 协程运行时（engine=swoole）。
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class TcpClientAsyncPoolTest extends TestCase
{
    use StartsLocalServer;

    protected static ?string $testServerScript = __DIR__ . '/server/echo_server_2000.php';

    public static function setUpBeforeClass(): void
    {
        if (static::disableTestServersInEngine()) {
            return;
        }
        static::startTestServer();
    }

    public static function tearDownAfterClass(): void
    {
        static::stopAllTestServers();
        static::$testServersDisabled = false;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireEngineProcess();
        $this->skipIfTestServersDisabled();
    }

    protected function tearDown(): void
    {
        Runtime::setEventLoop(null);
        Runtime::setTimer(null);
        Runtime::setCoroutine(null);
        parent::tearDown();
    }

    public function testConcurrentRequestsOverAsyncPool(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('需要 swoole 协程运行时');
        }

        $results = [];
        Coroutine\run(function () use (&$results): void {
            $container = ApplicationContext::getContainer();
            Runtime::setEventLoop($container->get(EventLoopInterface::class));
            Runtime::setTimer($container->get(TimerInterface::class));
            Runtime::setCoroutine($container->get(CoroutineInterface::class));

            $proxy = new TcpClientProxy($container, [
                'host' => '127.0.0.1',
                'port' => static::serverPort(),
                'protocol' => FrameProtocol::class,
                'recv_timeout' => 2,
                'pool' => [
                    'min_active' => 1,
                    'max_active' => 2,
                    'wait_timeout' => 2,
                ],
            ]);

            self::assertTrue($proxy->use(static fn($connection) => $connection->getRawConnection()->isAsync()), '协程内池连接应当走异步');

            $channel = new Channel(2);
            foreach ([1, 2] as $index) {
                Coroutine::create(static function () use ($index, $proxy, $channel): void {
                    $channel->push($proxy->use(static fn($connection) => $connection->sendAndRecv('echo-' . $index)));
                });
            }

            for ($i = 0; $i < 2; ++$i) {
                $results[] = $channel->pop(5);
            }
        });

        sort($results);
        self::assertSame(['echo-1', 'echo-2'], $results, '两个协程的响应不能串号');
    }
}
