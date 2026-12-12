<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Larmias\Client\Constants;
use Larmias\Client\WebSocket\Frame;
use Larmias\Client\WebSocketClient;
use Larmias\Testing\Traits\StartsLocalServer;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Swoole\Coroutine;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class WebSocketClientTest extends TestCase
{
    use StartsLocalServer;

    protected static int $echoPort;

    protected static int $rawPort;

    public static function setUpBeforeClass(): void
    {
        if (static::disableTestServersInEngine()) {
            return;
        }
        static::$echoPort = static::startTestServer(__DIR__ . '/server/ws_echo_server.php');
        static::$rawPort = static::startTestServer(__DIR__ . '/server/ws_raw_server.php');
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

    public function testAsyncFirstFrameAcrossHandshakeBoundary(): void
    {
        $this->bindSwooleEventLoop();
        foreach (['piggyback', 'first-byte', 'frame-header'] as $path) {
            $this->runInCoroutine(function () use ($path): void {
                $frames = [];
                $client = new WebSocketClient(['uri' => static::serverUri($path), 'async' => true]);
                $client->on(Constants::EVENT_CONNECT, function () use ($client, &$frames): void {
                    $client->on(Constants::EVENT_DATA, function (Frame $frame) use (&$frames): void {
                        $frames[] = $frame->getPayload();
                    });
                });
                try {
                    $client->connect();
                    for ($i = 0; $i < 100 && ! $frames; ++$i) {
                        Coroutine::sleep(0.01);
                    }
                    self::assertSame(['early'], $frames, $path);
                } finally {
                    $client->destroy();
                }
            });
        }
    }

    public function testConnectCallbackCanDiscardPiggybackedFrame(): void
    {
        $this->bindSwooleEventLoop();
        $client = new WebSocketClient(['uri' => static::serverUri('piggyback'), 'async' => true]);
        $frames = [];
        $client->on(Constants::EVENT_CONNECT, fn () => $client->close());
        $client->on(Constants::EVENT_DATA, static function (Frame $frame) use (&$frames): void {
            $frames[] = $frame;
        });
        $client->connect();
        self::assertFalse($client->isConnected());
        self::assertSame([], $frames);
    }

    public function testPeerCloseAndReconnect(): void
    {
        foreach (['piggyback' => true, 'reject' => false] as $next => $success) {
            $client = new WebSocketClient(['uri' => static::serverUri('drop'), 'break_reconnect' => true]);
            $events = [];
            $client->on(Constants::EVENT_CLOSE, function () use (&$events, $client, $next): void {
                $events[] = ['close', $client->isHandshake()];
                $client->setOptions(['uri' => static::serverUri($next)]);
            });
            $client->on(Constants::EVENT_RECONNECT, function () use (&$events, $client): void {
                $events[] = ['reconnect', $client->isHandshake()];
            });
            $client->connect();
            self::assertNull($client->recv(['timeout' => 1]));
            self::assertSame($success, $client->isConnected());
            self::assertSame($success ? [['close', false], ['reconnect', true]] : [['close', false]], $events);
            $client->destroy();
        }
    }

    public function testParseUri(): void
    {
        $client = new WebSocketClient(['uri' => 'wss://example.com:8443/chat?token=abc']);
        $options = $client->getOptions();

        $this->assertTrue($options['ssl']);
        $this->assertSame('example.com', $options['host']);
        $this->assertSame(8443, $options['port']);
        $this->assertSame('/chat', $options['path']);
        $this->assertSame('token=abc', $options['query']);

        $this->expectException(RuntimeException::class);
        new WebSocketClient(['uri' => 'http://example.com']);
    }

    public function testTextAndBinaryEcho(): void
    {
        $client = new WebSocketClient(['uri' => 'ws://127.0.0.1:' . static::$echoPort . '/echo']);
        $this->assertTrue($client->connect());
        $this->assertTrue($client->isConnected());
        $this->assertTrue($client->isHandshake());

        $client->sendText('hello');
        $frame = $client->recv(['timeout' => 3]);
        $this->assertInstanceOf(Frame::class, $frame);
        $this->assertTrue($frame->isText());
        $this->assertSame('hello', $frame->getPayload());

        $client->sendBinary("\x00\x01\x02binary");
        $frame = $client->recv(['timeout' => 3]);
        $this->assertInstanceOf(Frame::class, $frame);
        $this->assertTrue($frame->isBinary());
        $this->assertSame("\x00\x01\x02binary", $frame->getPayload());

        $client->close();
        $this->assertFalse($client->isConnected());
    }

    public function testCloseEventFiresOnce(): void
    {
        $closeCount = 0;
        $client = new WebSocketClient(['uri' => 'ws://127.0.0.1:' . static::$echoPort . '/close']);
        $client->on(Constants::EVENT_CLOSE, function () use (&$closeCount): void {
            ++$closeCount;
        });

        $this->assertTrue($client->connect());
        $this->assertTrue($client->close());
        $this->assertSame(1, $closeCount);
        $this->assertFalse($client->isConnected());
    }

    public function testHandshakeKeepsPiggybackedFrame(): void
    {
        $client = new WebSocketClient(['uri' => 'ws://127.0.0.1:' . static::$rawPort . '/piggyback']);
        $this->assertTrue($client->connect());

        $frame = $client->recv(['timeout' => 3]);
        $this->assertInstanceOf(Frame::class, $frame);
        $this->assertSame('early', $frame->getPayload());

        $client->close();
    }

    private static function serverUri(string $path): string
    {
        return 'ws://127.0.0.1:' . static::$rawPort . '/' . $path;
    }
}
