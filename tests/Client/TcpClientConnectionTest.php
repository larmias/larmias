<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Larmias\Client\Pool\TcpClientConnection;
use Larmias\Client\Runtime;
use Larmias\Client\TcpClient;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * 池连接的归还语义：在途请求、读取失败都视为脏，不能回到空闲队列。
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class TcpClientConnectionTest extends TestCase
{
    protected function tearDown(): void
    {
        Runtime::setEventLoop(null);
        Runtime::setTimer(null);
        Runtime::setCoroutine(null);
        parent::tearDown();
    }

    public function testResetTrueWhenIdle(): void
    {
        $connection = $this->makeConnection();

        self::assertTrue($connection->reset());
    }

    public function testSendLeavesAwaitingReply(): void
    {
        $connection = $this->makeConnection();

        self::assertSame(4, $connection->send('req'));
        self::assertFalse($connection->reset(), '已发送但未收到响应时不能归还');
    }

    public function testRecvClearsAwaitingReply(): void
    {
        $connection = $this->makeConnection();

        $connection->send('req');
        self::assertSame('resp', $connection->recv());

        self::assertTrue($connection->reset(), '完成一次收发后可以归还');
    }

    public function testFailedRecvMarksBroken(): void
    {
        $connection = $this->makeConnection(['recv' => false]);

        $connection->send('req');
        self::assertFalse($connection->recv());

        self::assertFalse($connection->reset(), '读取失败后连接可能残留迟到响应，必须销毁');
    }

    public function testAsyncEnabledOnlyWhenRuntimeSupports(): void
    {
        $connection = $this->makeConnection();
        self::assertFalse($connection->asyncOption(), '没有事件循环/定时器时不能走异步');

        Runtime::setEventLoop($this->createMock(EventLoopInterface::class));
        Runtime::setTimer($this->createMock(TimerInterface::class));

        $connection = $this->makeConnection();
        self::assertFalse($connection->asyncOption(), '不在协程里时异步读不会等待，必须退回同步');

        $coroutine = $this->createMock(CoroutineInterface::class);
        $coroutine->method('isCoroutine')->willReturn(true);
        Runtime::setCoroutine($coroutine);

        $connection = $this->makeConnection();
        self::assertTrue($connection->asyncOption(), '协程 + 事件循环 + 定时器就绪后默认走异步');
    }

    /**
     * @param array<string, mixed> $results
     */
    private function makeConnection(array $results = []): TcpClientConnectionDouble
    {
        $connection = new TcpClientConnectionDouble(['host' => '127.0.0.1', 'port' => 1]);
        $connection->stub = new TcpClientStub($results);
        $connection->connect();

        return $connection;
    }
}

class TcpClientConnectionDouble extends TcpClientConnection
{
    public TcpClientStub $stub;

    public function connect(): bool
    {
        $this->client = $this->stub;

        return true;
    }

    public function asyncOption(): bool
    {
        return (bool)$this->config['async'];
    }
}

class TcpClientStub extends TcpClient
{
    /**
     * @var array<string, mixed>
     */
    private array $results = [];

    public function __construct(array $results = [])
    {
        $this->results = $results;
    }

    public function __destruct()
    {
        // 桩对象没有真实 socket，屏蔽父类析构里的 destroy()
    }

    public function isConnected(): bool
    {
        return true;
    }

    public function isIdle(): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function send(string $data, array $options = []): int|false
    {
        return $this->results['send'] ?? 4;
    }

    public function recv(array $options = []): mixed
    {
        return $this->results['recv'] ?? 'resp';
    }

    public function sendAndRecv(string $data, array $options = []): mixed
    {
        return $this->results['sendAndRecv'] ?? 'resp';
    }
}
