<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Larmias\Client\Constants;
use Larmias\Client\TcpClient;
use Larmias\Client\WebSocket\Frame;
use Larmias\Client\WebSocket\Protocol;
use Larmias\Client\WebSocketClient;
use Larmias\Contracts\Protocol\ProtocolException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use function base64_encode;
use function chr;
use function count;
use function pack;
use function sha1;
use function str_repeat;
use function strlen;

/**
 * WebSocket 回调生命周期、协议错误重连策略、握手与帧校验回归测试。
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class WebSocketSecurityTest extends TestCase
{
    public function testAsyncCallbackPingHandlesControlFrameAndNotifiesUser(): void
    {
        $tcp = new WsAsyncCallbackTcpClientStub();
        $ws = new WsSecurityClientStub(['break_reconnect' => false]);
        $ws->bootForTest($tcp);
        $dataEvents = [];
        $received = [];
        $ws->on(Constants::EVENT_DATA, static function (Frame $frame) use (&$dataEvents): void {
            $dataEvents[] = $frame;
        });

        self::assertNull($ws->recv(['success' => static function (mixed $frame) use (&$received): void {
            $received[] = $frame;
        }]));
        $success = $tcp->lastRecvOptions()['success'];
        $ping = Frame::ping('abc', false);
        $success($ping);

        self::assertSame([$ping], $received);
        self::assertCount(1, $dataEvents);
        self::assertCount(1, $tcp->sentPayloads);
        $pong = Frame::decode($tcp->sentPayloads[0]);
        self::assertTrue($pong->isPong());
        self::assertSame('abc', $pong->getPayload());
        self::assertGreaterThan(0.0, $ws->lastFrameTime());
    }

    public function testAsyncCallbackCloseHandshakeFiresCloseOnce(): void
    {
        $tcp = new WsAsyncCallbackTcpClientStub();
        $ws = new WsSecurityClientStub(['break_reconnect' => false]);
        $ws->bootForTest($tcp);
        $closeEvents = 0;
        $ws->on(Constants::EVENT_CLOSE, static function () use (&$closeEvents): void {
            ++$closeEvents;
        });
        $received = [];
        $ws->recv(['success' => static function (mixed $frame) use (&$received): void {
            $received[] = $frame;
        }]);
        $success = $tcp->lastRecvOptions()['success'];
        $close = Frame::close(1000, 'bye', false);
        $success($close);

        self::assertSame([$close], $received);
        self::assertSame(1, $closeEvents);
        self::assertFalse($ws->isHandshake());
        self::assertFalse($ws->isConnected());
        self::assertGreaterThanOrEqual(1, count($tcp->sentPayloads));
    }

    public function testAsyncCallbackDataFrameDispatchesAndNotifiesOnce(): void
    {
        $tcp = new WsAsyncCallbackTcpClientStub();
        $ws = new WsSecurityClientStub();
        $ws->bootForTest($tcp);
        $dataEvents = 0;
        $ws->on(Constants::EVENT_DATA, static function () use (&$dataEvents): void {
            ++$dataEvents;
        });
        $received = [];
        $ws->recv(['success' => static function (mixed $frame) use (&$received): void {
            $received[] = $frame;
        }]);
        $frame = Frame::text('hello', true, false);
        $tcp->lastRecvOptions()['success']($frame);

        self::assertSame(1, $dataEvents);
        self::assertSame([$frame], $received);
        self::assertSame([], $tcp->sentPayloads);
    }

    public function testAsyncCallbackExceptionIsNotTreatedAsProtocolError(): void
    {
        $tcp = new WsAsyncCallbackTcpClientStub();
        $ws = new WsSecurityClientStub();
        $ws->bootForTest($tcp);
        $errors = [];
        $tcp->on(Constants::EVENT_ERROR, static function (Throwable $e) use (&$errors): void {
            $errors[] = $e;
        });
        $ws->recv(['success' => static function (): void {
            throw new RuntimeException('user callback failed');
        }]);

        $tcp->deliver(Frame::text('hi', true, false));

        self::assertCount(1, $errors);
        self::assertSame('user callback failed', $errors[0]->getMessage());
        self::assertTrue($ws->isHandshake());
        self::assertTrue($ws->isConnected());
        self::assertFalse($tcp->protocolError);
    }

    public function testOldConnectionCallbackCannotAffectNewConnection(): void
    {
        $first = new WsAsyncCallbackTcpClientStub();
        $second = new WsAsyncCallbackTcpClientStub();
        $ws = new WsSecurityClientStub();
        $ws->bootForTest($first);
        $dataEvents = 0;
        $closeEvents = 0;
        $ws->on(Constants::EVENT_DATA, static function () use (&$dataEvents): void {
            ++$dataEvents;
        });
        $ws->on(Constants::EVENT_CLOSE, static function () use (&$closeEvents): void {
            ++$closeEvents;
        });
        $received = [];
        $ws->recv(['success' => static function (mixed $frame) use (&$received): void {
            $received[] = $frame;
        }]);
        $oldCallback = $first->lastRecvOptions()['success'];

        $ws->replaceClient($second);
        $oldCallback(Frame::ping('x', false));
        $oldCallback(Frame::close(1000, '', false));

        self::assertSame(0, $dataEvents);
        self::assertSame(0, $closeEvents);
        self::assertSame([], $received);
        self::assertSame([], $second->sentPayloads);
        self::assertTrue($ws->isConnected());
        self::assertTrue($ws->isHandshake());
    }

    public function testAsyncProtocolErrorDoesNotReconnectButNetworkErrorDoes(): void
    {
        $tcp = new WsAsyncCallbackTcpClientStub();
        $tcp->protocolError = true;
        $ws = new WsSecurityClientStub(['break_reconnect' => true]);
        $ws->bootForTest($tcp);
        $ws->registerEventsForTest();
        $closeEvents = 0;
        $ws->on(Constants::EVENT_CLOSE, static function () use (&$closeEvents): void {
            ++$closeEvents;
        });

        $tcp->fireEvent(Constants::EVENT_ERROR, new ProtocolException('Invalid WebSocket frame: bad'));
        $tcp->fireEvent(Constants::EVENT_CLOSE, $tcp);

        self::assertSame(1, $closeEvents);
        self::assertSame(0, $ws->reconnectCalls, '协议错误不能触发自动重连');

        $tcp = new WsAsyncCallbackTcpClientStub();
        $tcp->protocolError = false;
        $ws = new WsSecurityClientStub(['break_reconnect' => true]);
        $ws->bootForTest($tcp);
        $ws->registerEventsForTest();
        $tcp->fireEvent(Constants::EVENT_ERROR, new RuntimeException('Failed to write to async connection'));
        $tcp->fireEvent(Constants::EVENT_CLOSE, $tcp);

        self::assertSame(1, $ws->reconnectCalls, '普通网络错误仍按 break_reconnect 重连');
    }

    public function testSyncProtocolErrorDoesNotReconnect(): void
    {
        $tcp = new WsAsyncCallbackTcpClientStub();
        $ws = new WsSecurityClientStub(['break_reconnect' => true]);
        $ws->bootForTest($tcp);
        $errors = [];
        $ws->on(Constants::EVENT_ERROR, static function (Throwable $e) use (&$errors): void {
            $errors[] = $e;
        });
        $ws->failProtocolForTest(new ProtocolException('Invalid WebSocket frame: bad'));

        self::assertCount(1, $errors);
        self::assertSame(0, $ws->reconnectCalls);
        self::assertFalse($ws->isConnected());
    }

    public function testHandshakeRequiresUpgradeConnectionAndAnchoredStatusLine(): void
    {
        $key = 'test-key';
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        $ws = new WsSecurityClientStub();
        $ws->setHandshakeKeyForTest($key);

        self::assertTrue($ws->validateHandshakeForTest(
            "HTTP/1.1 101 Switching Protocols\r\nUpgrade: WebSocket\r\nConnection: keep-alive, Upgrade\r\n"
            . "Sec-WebSocket-Accept: {$accept}\r\n\r\n"
        ));
        self::assertFalse($ws->validateHandshakeForTest(
            "HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n"
        ), '缺少 Upgrade 头必须失败');
        self::assertFalse($ws->validateHandshakeForTest(
            "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n"
        ), '缺少 Connection 头必须失败');
        self::assertFalse($ws->validateHandshakeForTest(
            "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: close\r\n"
            . "Sec-WebSocket-Accept: {$accept}\r\n\r\n"
        ), 'Connection 不包含 Upgrade 必须失败');
        self::assertFalse($ws->validateHandshakeForTest(
            "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: invalid\r\n\r\n"
        ), 'Accept 不匹配必须失败');
        self::assertFalse($ws->validateHandshakeForTest(
            "HTTP/1.1 200 OK\r\nX-Info: HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n"
        ), '状态行必须从响应起始位置匹配');
    }

    public function testProtocolRejectsMalformedServerFrames(): void
    {
        $protocol = new Protocol();
        $cases = [
            'masked' => Frame::text('x')->encode(),
            'rsv' => chr(0xC1) . chr(0x01) . 'x',
            'opcode' => chr(0x83) . chr(0x00),
            'close-length' => chr(0x88) . chr(0x01) . "\x00",
            'close-code' => chr(0x88) . chr(0x02) . pack('n', 1005),
            'close-reason-utf8' => chr(0x88) . chr(0x03) . pack('n', 1000) . "\xFF",
            'text-utf8' => chr(0x81) . chr(0x01) . "\xFF",
            'non-minimal-16' => chr(0x81) . chr(126) . pack('n', 5) . 'hello',
            'non-minimal-64' => chr(0x81) . chr(127) . pack('J', 5) . 'hello',
        ];
        foreach ($cases as $name => $wire) {
            try {
                $protocol->unpack($wire);
                self::fail('非法帧必须被拒绝: ' . $name);
            } catch (ProtocolException $e) {
                self::assertNotSame('', $e->getMessage(), $name);
            }
        }

        try {
            $protocol->input(chr(0x81) . chr(126) . pack('n', 5));
            self::fail('非最短 16 位长度编码必须在声明解析阶段被拒绝');
        } catch (ProtocolException $e) {
            self::assertStringContainsString('non-minimal', $e->getMessage());
        }
    }

    public function testProtocolAcceptsValidFramesAndCloseCodes(): void
    {
        $protocol = new Protocol();
        foreach ([1000, 1003, 1014, 3000, 4999] as $code) {
            $frame = $protocol->unpack(Frame::close($code, 'bye', false)->encode());
            self::assertTrue($frame->isClose());
            self::assertSame($code, $frame->getCloseCode());
            self::assertSame('bye', $frame->getCloseReason());
        }
        self::assertTrue($protocol->unpack(Frame::text('hello', true, false)->encode())->isText());
        self::assertTrue($protocol->unpack(Frame::binary("\x00\x01", true, false)->encode())->isBinary());
        self::assertTrue($protocol->unpack(Frame::ping('p', false)->encode())->isPing());
        self::assertTrue($protocol->unpack(Frame::pong('p', false)->encode())->isPong());
        $large = str_repeat('a', 126);
        self::assertSame($large, $protocol->unpack(Frame::binary($large, true, false)->encode())->getPayload());
        $fragment = Frame::create('part', Frame::OPCODE_TEXT, false, false);
        $decoded = $protocol->unpack($fragment->encode());
        self::assertFalse($decoded->isFin());
        self::assertSame(Frame::OPCODE_TEXT, $decoded->getOpcode());
    }

    public function testFragmentedInvalidUtf8MessageFailsProtocol(): void
    {
        $tcp = new WsAsyncCallbackTcpClientStub();
        $tcp->async = false;
        $tcp->script = [
            Frame::create("a\xFF", Frame::OPCODE_TEXT, false, false),
            Frame::create('b', Frame::OPCODE_CONTINUATION, true, false),
        ];
        $ws = new WsSecurityClientStub();
        $errors = [];
        $ws->on(Constants::EVENT_ERROR, static function (Throwable $e) use (&$errors): void {
            $errors[] = $e;
        });
        $ws->bootForTest($tcp);

        self::assertNull($ws->recvMessage(['timeout' => 0.1]));
        self::assertCount(1, $errors);
        self::assertStringContainsString('UTF-8', $errors[0]->getMessage());
    }

    public function testSyncRecvRejectsMaskedFrameFromCustomProtocol(): void
    {
        $tcp = new WsAsyncCallbackTcpClientStub();
        $tcp->async = false;
        $tcp->nextResult = new Frame();
        $tcp->nextResult->setMasked(true);
        $tcp->nextResult->setPayload('x');
        $tcp->nextResult->setOpcode(Frame::OPCODE_TEXT);
        $ws = new WsSecurityClientStub(['break_reconnect' => true]);
        $ws->bootForTest($tcp);
        $errors = [];
        $ws->on(Constants::EVENT_ERROR, static function (Throwable $e) use (&$errors): void {
            $errors[] = $e;
        });

        self::assertNull($ws->recv());
        self::assertCount(1, $errors);
        self::assertStringContainsString('masked', $errors[0]->getMessage());
        self::assertFalse($ws->isConnected());
    }
}

class WsAsyncCallbackTcpClientStub extends TcpClient
{
    public array $recvOptions = [];

    public array $sentPayloads = [];

    public bool $connected = true;

    public bool $closed = false;

    public bool $async = true;

    public bool $protocolError = false;

    public array $script = [];

    public ?Frame $nextResult = null;

    public function __construct()
    {
    }

    public function __destruct()
    {
    }

    public function isAsync(): bool
    {
        return $this->async;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function hasProtocolError(): bool
    {
        return $this->protocolError;
    }

    public function recv(array $options = []): mixed
    {
        $this->recvOptions[] = $options;
        if (!$this->async && $this->nextResult !== null) {
            return $this->nextResult;
        }
        if (!$this->async && $this->script !== []) {
            return array_shift($this->script);
        }
        return null;
    }

    public function send(string $data, array $options = []): int|false
    {
        $this->sentPayloads[] = $data;
        return strlen($data);
    }

    public function destroy(bool $destroy = true): bool
    {
        $this->closed = true;
        $this->connected = false;
        return true;
    }

    public function lastRecvOptions(): array
    {
        $options = end($this->recvOptions);
        return $options === false ? [] : $options;
    }

    public function deliver(mixed $frame): void
    {
        $options = $this->lastRecvOptions();
        if (isset($options['success'])) {
            $this->invokeRecvCallback($options['success'], $frame);
        }
    }
}

class WsSecurityClientStub extends WebSocketClient
{
    public int $reconnectCalls = 0;

    public array $script = [];

    public function bootForTest(TcpClient $client): void
    {
        $this->client = $client;
        $this->isHandshake = true;
    }

    public function registerEventsForTest(): void
    {
        $this->registerClientEvents();
    }

    public function replaceClient(TcpClient $client): void
    {
        $this->client = $client;
        $this->isHandshake = true;
    }

    public function lastFrameTime(): float
    {
        return $this->lastFrameAt;
    }

    public function setHandshakeKeyForTest(string $key): void
    {
        $this->secWebSocketKey = $key;
    }

    public function validateHandshakeForTest(string $response): bool
    {
        return $this->validateHandshakeResponse($response);
    }

    public function failProtocolForTest(Throwable $e): void
    {
        $this->failProtocol($e);
    }

    public function reconnect(): bool
    {
        ++$this->reconnectCalls;
        $this->isHandshake = true;
        return true;
    }

    public function getClientForTest(): ?TcpClient
    {
        return $this->client;
    }
}
