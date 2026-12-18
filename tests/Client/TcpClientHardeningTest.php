<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use InvalidArgumentException;
use Larmias\Client\AsyncConnection;
use Larmias\Client\Constants;
use Larmias\Client\Pool\TcpClientConnection;
use Larmias\Client\Runtime;
use Larmias\Client\Socket;
use Larmias\Client\TcpClient;
use Larmias\Contracts\Client\SocketInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TimerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplQueue;
use Throwable;
use ValueError;
use function array_fill;
use function count;
use function hrtime;
use function strlen;

/**
 * TcpClient 状态、心跳、同步写与 Socket 资源清理回归测试。
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class TcpClientHardeningTest extends TestCase
{
    protected function tearDown(): void
    {
        Runtime::setEventLoop(null);
        Runtime::setTimer(null);
        Runtime::setCoroutine(null);
        parent::tearDown();
    }

    public function testAsyncIdleRejectsPendingWritesUntilFlushed(): void
    {
        $socket = new HardeningFakeSocket();
        $socket->connected = true;
        $socket->sendResults = [2];
        $loop = new HardeningFakeEventLoop();
        $connection = new AsyncConnection($loop, $socket, false);
        $client = new HardeningTcpClientStub($socket, ['async' => true]);
        $client->bootAsyncConnection($connection);

        self::assertSame(2, $connection->send('hello'));
        self::assertTrue($connection->hasPendingWrites());
        self::assertFalse($client->isIdle(), '底层仍有待写字节时连接不能判定为空闲');

        $poolConnection = new HardeningPoolConnection();
        $poolConnection->bootClient($client);
        self::assertFalse($poolConnection->reset(), '池连接存在待写数据时不能归还');

        $socket->sendResults = [3];
        $connection->onWrite();
        self::assertFalse($connection->hasPendingWrites());
        self::assertTrue($client->isIdle());
        self::assertTrue($poolConnection->reset());
    }

    public function testSyncPingFalseClosesConnection(): void
    {
        $socket = new HardeningFakeSocket();
        $timer = new HardeningFakeTimer();
        Runtime::setTimer($timer);
        Runtime::setEventLoop(new HardeningFakeEventLoop());

        $client = new HardeningTcpClientStub($socket, [
            'ping_interval' => 100,
            'break_reconnect' => false,
        ]);
        $client->pingResult = false;
        $closes = 0;
        $client->on(Constants::EVENT_CLOSE, static function () use (&$closes): void {
            ++$closes;
        });

        self::assertTrue($client->connect());
        self::assertCount(1, $timer->ticks);
        $timer->fireTick();

        self::assertSame(1, $client->pingCalls);
        self::assertTrue($socket->closed, 'ping 返回 false 时必须关闭脏连接');
        self::assertSame(0, count($timer->ticks), '关闭后心跳定时器必须清理');
        self::assertSame(1, $closes);
    }

    public function testSyncPingFalseReconnectsWhenEnabled(): void
    {
        $socket = new HardeningFakeSocket();
        $timer = new HardeningFakeTimer();
        Runtime::setTimer($timer);
        Runtime::setEventLoop(new HardeningFakeEventLoop());

        $client = new HardeningTcpClientStub($socket, [
            'ping_interval' => 100,
            'break_reconnect' => true,
        ]);
        $client->pingResult = false;
        $reconnects = 0;
        $client->on(Constants::EVENT_RECONNECT, static function () use (&$reconnects): void {
            ++$reconnects;
        });

        self::assertTrue($client->connect());
        $timer->fireTick();

        self::assertSame(1, $reconnects);
        self::assertSame(2, $socket->connectCalls);
        self::assertCount(1, $timer->ticks, '重连后只保留一组心跳定时器');
    }

    public function testAsyncPingTimeoutCleansWaiterAndClosesConnection(): void
    {
        [$client, $socket, $timer, $connection] = $this->makeAsyncPingClient(['ping_timeout' => 0.5]);

        self::assertTrue($client->ping());
        self::assertTrue($client->exposePingPending());
        self::assertSame(1, $client->exposeWaiterCount());
        self::assertCount(1, $timer->afters);
        self::assertCount(1, $socket->sent);

        // 上一轮未结束前不叠加新等待者
        self::assertTrue($client->ping());
        self::assertSame(1, $client->exposeWaiterCount());
        self::assertCount(1, $timer->afters);
        self::assertCount(1, $socket->sent);

        $timer->fireAfter();

        self::assertFalse($client->exposePingPending());
        self::assertSame(0, $client->exposeWaiterCount());
        self::assertFalse($client->isLastPongMatched());
        self::assertTrue($socket->closed);
        self::assertFalse($connection->isConnected());
    }

    public function testAsyncPingWrongPongDoesNotReusePreviousMatch(): void
    {
        [$client, $socket, $timer] = $this->makeAsyncPingClient(['ping_timeout' => 1.0]);

        self::assertTrue($client->ping());
        $client->deliverToWaiter('PONG');
        self::assertTrue($client->isLastPongMatched());
        self::assertFalse($socket->closed);
        self::assertSame(0, $client->exposeWaiterCount());

        self::assertTrue($client->ping());
        self::assertFalse($client->isLastPongMatched(), '新一轮探测前必须重置匹配状态');
        $client->deliverToWaiter('WRONG');
        self::assertFalse($client->isLastPongMatched());
        self::assertTrue($socket->closed);
        self::assertSame(0, $client->exposeWaiterCount());
    }

    public function testDestroyCleansHeartbeatWaiterAndTimer(): void
    {
        [$client, $socket, $timer] = $this->makeAsyncPingClient(['ping_timeout' => 1.0]);

        self::assertTrue($client->ping());
        self::assertSame(1, $client->exposeWaiterCount());
        self::assertCount(1, $timer->afters);

        $client->destroy(true);

        self::assertFalse($client->exposePingPending());
        self::assertSame(0, $client->exposeWaiterCount());
        self::assertCount(0, $timer->afters);
        self::assertTrue($socket->closed);
    }

    public function testSyncSendFalseFailsWithoutRetryLoop(): void
    {
        $socket = new HardeningFakeSocket();
        $socket->sendResults = [false];
        $client = new HardeningTcpClientStub($socket, ['timeout' => 0, 'send_timeout' => 0]);
        self::assertTrue($client->connect());

        $start = hrtime(true);
        self::assertFalse($client->send('abc'));
        self::assertLessThan(500, (hrtime(true) - $start) / 1e6);
        self::assertCount(1, $socket->sentPayloads);
        self::assertTrue($socket->closed);
    }

    public function testSyncSendPartialThenFalseDoesNotResend(): void
    {
        $socket = new HardeningFakeSocket();
        $socket->sendResults = [2, false];
        $client = new HardeningTcpClientStub($socket, ['timeout' => 0, 'send_timeout' => 0]);
        self::assertTrue($client->connect());

        self::assertFalse($client->send('abcdef'));
        self::assertSame(['abcdef', 'cdef'], $socket->sentPayloads);
        self::assertTrue($socket->closed);
    }

    public function testSyncSendZeroRetriesUntilWritableAndDeadline(): void
    {
        $socket = new HardeningFakeSocket();
        $socket->sendResults = [0, 4];
        $client = new HardeningTcpClientStub($socket, ['timeout' => 1, 'wait_sleep' => 0.001]);
        self::assertTrue($client->connect());
        self::assertSame(4, $client->send('abcd'));
        self::assertFalse($socket->closed);

        $socket = new HardeningFakeSocket();
        $socket->sendResults = array_fill(0, 200, 0);
        $client = new HardeningTcpClientStub($socket, ['timeout' => 0.02, 'wait_sleep' => 0.005]);
        self::assertTrue($client->connect());
        $start = hrtime(true);
        self::assertFalse($client->send('abcd'));
        self::assertLessThan(500, (hrtime(true) - $start) / 1e6);
        self::assertTrue($socket->closed);
    }

    public function testConnectFalseAndExceptionDoNotFireConnectEvent(): void
    {
        $socket = new HardeningFakeSocket();
        $socket->connectResult = false;
        $client = new HardeningTcpClientStub($socket);
        $events = 0;
        $client->on(Constants::EVENT_CONNECT, static function () use (&$events): void {
            ++$events;
        });

        self::assertFalse($client->connect());
        self::assertSame(0, $events);

        $socket = new HardeningFakeSocket();
        $socket->connectException = new RuntimeException('boom');
        $client = new HardeningTcpClientStub($socket);
        $events = 0;
        $client->on(Constants::EVENT_CONNECT, static function () use (&$events): void {
            ++$events;
        });
        try {
            $client->connect();
            self::fail('底层连接异常必须向外传播');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        self::assertSame(0, $events);

        $socket = new HardeningFakeSocket();
        $client = new HardeningTcpClientStub($socket);
        $events = 0;
        $client->on(Constants::EVENT_CONNECT, static function () use (&$events): void {
            ++$events;
        });
        self::assertTrue($client->connect());
        self::assertTrue($client->connect());
        self::assertSame(1, $events, 'Connect 事件只能触发一次');
    }

    public function testSocketRestoresErrorHandlerOnExceptionAndSuccess(): void
    {
        $marker = static function (): bool {
            return true;
        };
        $noop = static function (): bool {
            return true;
        };
        $original = set_error_handler($marker);
        try {
            $socket = new Socket(['context' => [0 => 'x']]);
            $caught = null;
            try {
                $socket->connect('127.0.0.1', 1, 0.1);
            } catch (Throwable $e) {
                $caught = $e;
            }
            self::assertInstanceOf(ValueError::class, $caught, '原异常必须保持原样，不被 finally 覆盖');
            self::assertStringContainsString('Options should have the form', $caught->getMessage());
            self::assertSame($marker, set_error_handler($noop), '异常路径必须恢复原错误处理器');
            restore_error_handler();

            $socket = new Socket(['context' => 'not-an-array']);
            try {
                $socket->connect('127.0.0.1', 1, 0.1);
                self::fail('非法 context 必须抛出 InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('context', $e->getMessage());
            }

            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            self::assertIsResource($server, $errstr);
            $address = stream_socket_get_name($server, false);
            $port = (int)substr($address, strrpos($address, ':') + 1);
            $socket = new Socket();
            try {
                self::assertTrue($socket->connect('127.0.0.1', $port, 1));
            } finally {
                $socket->close();
                fclose($server);
            }
            self::assertSame($marker, set_error_handler($noop), '正常路径必须恢复原错误处理器');
            restore_error_handler();
        } finally {
            restore_error_handler();
            if ($original !== null) {
                set_error_handler($original);
            }
        }
    }

    /**
     * @return array{0: HardeningAsyncPingClient, 1: HardeningFakeSocket, 2: HardeningFakeTimer, 3: AsyncConnection}
     */
    private function makeAsyncPingClient(array $options): array
    {
        $socket = new HardeningFakeSocket();
        $socket->connected = true;
        $timer = new HardeningFakeTimer();
        $loop = new HardeningFakeEventLoop();
        Runtime::setTimer($timer);
        Runtime::setEventLoop($loop);
        Runtime::setCoroutine(null);

        $connection = new AsyncConnection($loop, $socket, false);
        $client = new HardeningAsyncPingClient($options);
        $client->bootAsync($socket, $connection);

        return [$client, $socket, $timer, $connection];
    }
}

class HardeningFakeTimer implements TimerInterface
{
    public array $ticks = [];

    public array $afters = [];

    public array $deleted = [];

    private int $nextId = 1;

    public function tick(int $duration, callable $func, array $args = []): int
    {
        $id = $this->nextId++;
        $this->ticks[$id] = ['duration' => $duration, 'func' => $func, 'args' => $args];
        return $id;
    }

    public function after(int $duration, callable $func, array $args = []): int
    {
        $id = $this->nextId++;
        $this->afters[$id] = ['duration' => $duration, 'func' => $func, 'args' => $args];
        return $id;
    }

    public function sleep(float $seconds): void
    {
    }

    public function del(int $timerId): bool
    {
        $this->deleted[$timerId] = true;
        unset($this->ticks[$timerId], $this->afters[$timerId]);
        return true;
    }

    public function clear(): bool
    {
        $this->ticks = [];
        $this->afters = [];
        return true;
    }

    public function fireTick(): void
    {
        $entry = reset($this->ticks);
        if ($entry === false) {
            return;
        }
        call_user_func_array($entry['func'], $entry['args']);
    }

    public function fireAfter(): void
    {
        foreach ($this->afters as $id => $entry) {
            unset($this->afters[$id]);
            call_user_func_array($entry['func'], $entry['args']);
            return;
        }
    }
}

class HardeningFakeEventLoop implements EventLoopInterface
{
    public function onReadable($stream, callable $func): bool
    {
        return true;
    }

    public function offReadable($stream): bool
    {
        return true;
    }

    public function onWritable($stream, callable $func): bool
    {
        return true;
    }

    public function offWritable($stream): bool
    {
        return true;
    }

    public function run(): void
    {
    }

    public function stop(): void
    {
    }
}

class HardeningFakeSocket implements SocketInterface
{
    public array $sendResults = [];

    public array $sent = [];

    public array $sentPayloads = [];

    public bool $connected = false;

    public bool $closed = false;

    public bool $connectResult = true;

    public ?Throwable $connectException = null;

    public int $connectCalls = 0;

    public function connect(string $host, int $port, float $timeout = 0): bool
    {
        ++$this->connectCalls;
        if ($this->connectException !== null) {
            throw $this->connectException;
        }
        if ($this->connectResult) {
            $this->connected = true;
        }
        return $this->connectResult;
    }

    public function setOptions(array $options = []): SocketInterface
    {
        return $this;
    }

    public function send(mixed $data): false|int
    {
        $data = (string)$data;
        $this->sent[] = $data;
        $this->sentPayloads[] = $data;
        $result = array_shift($this->sendResults);
        if ($result === null) {
            return strlen($data);
        }
        return $result;
    }

    public function recv(int $length = 65535): mixed
    {
        return '';
    }

    public function close(): bool
    {
        $this->closed = true;
        $this->connected = false;
        return true;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function getFd(): int
    {
        return 0;
    }

    public function exportResource(): mixed
    {
        return null;
    }
}

class HardeningTcpClientStub extends TcpClient
{
    public int $pingCalls = 0;

    public ?bool $pingResult = null;

    public function __construct(private SocketInterface $fakeSocket, array $options = [])
    {
        parent::__construct($options);
        $this->socket = $fakeSocket;
    }

    public function __destruct()
    {
    }

    public function ping(): bool
    {
        ++$this->pingCalls;
        return $this->pingResult ?? parent::ping();
    }

    public function bootAsyncConnection(AsyncConnection $connection): void
    {
        $this->asyncConn = $connection;
        $this->sendQueue = new SplQueue();
        $this->eventQueue = [];
    }
}

class HardeningAsyncPingClient extends TcpClient
{
    public function __construct(array $options = [])
    {
        parent::__construct($options);
    }

    public function __destruct()
    {
    }

    public function bootAsync(SocketInterface $socket, AsyncConnection $connection): void
    {
        $this->socket = $socket;
        $this->asyncConn = $connection;
        $this->sendQueue = new SplQueue();
        $this->eventQueue = [];
    }

    public function exposePingPending(): bool
    {
        return $this->pingPending;
    }

    public function exposeWaiterCount(): int
    {
        return count($this->eventQueue);
    }

    public function deliverToWaiter(mixed $data): void
    {
        foreach ($this->eventQueue as $waiter) {
            ($waiter['complete'])($data);
            return;
        }
    }
}

class HardeningPoolConnection extends TcpClientConnection
{
    public function __construct()
    {
        parent::__construct([]);
    }

    public function connect(): bool
    {
        return true;
    }

    public function bootClient(TcpClient $client): void
    {
        $this->client = $client;
    }
}
