<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Larmias\Client\AsyncConnection;
use Larmias\Client\Socket;
use Larmias\Client\TcpClient;
use Larmias\Codec\Protocol\FrameProtocol;
use Larmias\Contracts\Client\AsyncConnectionInterface;
use Larmias\Testing\Traits\StartsLocalServer;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Client as SwooleClient;

/**
 * 依赖本地 echo 服务的客户端测试，需在 swoole / workerman 引擎进程中运行。
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class TcpClientTest extends TestCase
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

    public function testSocketConnect(): void
    {
        $socket = new Socket();
        $socket->setOptions(['rw_timeout' => 0]);
        $this->assertTrue($socket->connect('127.0.0.1', static::serverPort(), 3));
        $this->assertTrue($socket->isConnected());
        $this->assertTrue($socket->close());
        $this->assertFalse($socket->isConnected());
    }

    public function testSocketDelayRead(): void
    {
        $socket = new Socket();
        $socket->setOptions(['rw_timeout' => 1]);
        $this->assertTrue($socket->connect('127.0.0.1', static::serverPort(), 3));
        $start = hrtime(true);
        self::assertSame('', $socket->recv());
        self::assertFalse($socket->isConnected());
        self::assertGreaterThanOrEqual(0.4, (hrtime(true) - $start) / 1e9);
        $socket->close();
    }

    public function testActiveEchoConnectionSurvivesIdleSweep(): void
    {
        $client = new TcpClient(['port' => static::serverPort(), 'recv_timeout' => 1]);
        $client->connect();
        try {
            foreach (range(1, 4) as $i) {
                self::assertSame("echo-{$i}", $client->sendAndRecv("echo-{$i}"));
                usleep(200000);
            }
        } finally {
            $client->destroy();
        }
    }

    public function testSwooleClient(): void
    {
        $this->requireExtension('swoole');
        $this->requireEngine('swoole');

        $this->runInCoroutine(function (): void {
            $client = new SwooleClient(SWOOLE_TCP);
            $connected = $client->connect('127.0.0.1', static::serverPort(), 3);
            $this->assertTrue($connected);
            for ($i = 0; $i < 100; ++$i) {
                $client->send('hello');
            }
            $this->assertIsString($client->recv());
            $this->assertTrue($client->close());
        });
    }

    public function testStickTcpClient(): void
    {
        $client = new TcpClient(['host' => '127.0.0.1', 'port' => static::serverPort()]);
        $connected = $client->connect();
        for ($i = 0; $i < 100; ++$i) {
            $client->send('hello');
        }
        $this->assertNotEmpty($client->recv());
        $this->assertTrue($connected);
    }

    public function testFrameTcpClient(): void
    {
        $client = new TcpClient([
            'host' => '127.0.0.1',
            'port' => static::serverPort(),
            'protocol' => FrameProtocol::class,
        ]);
        $connected = $client->connect();
        for ($i = 0; $i < 100; ++$i) {
            $client->send('hello');
        }
        $this->assertNotEmpty($client->recv());
        $this->assertTrue($connected);
    }

    public function testAsyncSocket(): void
    {
        $this->bindSwooleEventLoop();
        $this->runInCoroutine(function (): void {
            $socket = $this->container()->make(AsyncConnection::class, [], true);
            $socket->setOptions(['protocol' => FrameProtocol::class]);
            $received = new Channel(1);
            $socket->on(AsyncConnectionInterface::ON_DATA, static fn ($data) => $received->push($data));
            try {
                self::assertTrue($socket->connect('127.0.0.1', static::serverPort(), 3));
                self::assertGreaterThan(0, $socket->send('hello'));
                self::assertSame('hello', $received->pop(2));
            } finally {
                $socket->close();
            }
            self::assertFalse($socket->isConnected());
        });
    }
}
