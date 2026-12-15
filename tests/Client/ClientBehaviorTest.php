<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Larmias\Client\AsyncConnection;
use Larmias\Client\Constants;
use Larmias\Client\Http\ContentDecoder;
use Larmias\Client\Http\CookieJar;
use Larmias\Client\Http\Protocol;
use Larmias\Client\Http\Response;
use Larmias\Client\Http\SseEvent;
use Larmias\Client\Http\StreamParser;
use Larmias\Client\HttpClient;
use Larmias\Client\TcpClient;
use Larmias\Client\WebSocket\Frame;
use Larmias\Client\WebSocketClient;
use Larmias\Codec\Protocol\FrameProtocol;
use Larmias\Contracts\Client\AsyncConnectionInterface;
use Larmias\Contracts\Client\SocketInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\ProtocolInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SplQueue;
use Throwable;

use function array_shift;
use function fread;
use function fwrite;
use function rewind;
use function str_repeat;
use function str_split;
use function strlen;

/**
 * 客户端审查项回归测试（纯单元，不依赖引擎进程）.
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ClientBehaviorTest extends TestCase
{
    public function testSyncIdleRejectsPendingProtocolBuffer(): void
    {
        $client = new TcpClient(['protocol' => FrameProtocol::class]);
        self::assertTrue($client->isIdle());

        $frame = (new FrameProtocol())->pack('hello');
        $client->pushData(substr($frame, 0, 2));
        self::assertFalse($client->isIdle(), '协议缓冲区有半帧时不能归还连接池');

        $client->destroy();
    }

    public function testProtocolDecodesMultiMemberGzipResponse(): void
    {
        $compressed = gzencode('first') . gzencode('second');
        $wire = "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen($compressed) . "\r\n\r\n" . $compressed;
        $protocol = new Protocol();
        self::assertSame(strlen($wire), $protocol->input($wire));
        $response = $protocol->unpack($wire);
        self::assertSame('firstsecond', (string) $response->getBody());
        self::assertSame('', $response->getHeaderLine('Content-Encoding'));
    }

    public function testProtocolSinkDecodesMultiMemberGzipAndRejectsTruncation(): void
    {
        $compressed = gzencode('first') . gzencode('second');
        $wire = "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen($compressed) . "\r\n\r\n" . $compressed;
        $sink = fopen('php://temp', 'w+b');
        $protocol = new Protocol(false, $sink);
        self::assertSame(strlen($wire), $protocol->input($wire));
        $protocol->unpack($wire);
        rewind($sink);
        self::assertSame('firstsecond', fread($sink, 1024));
        fclose($sink);

        $truncated = substr(gzencode('hello'), 0, -3);
        $wire = "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen($truncated) . "\r\n\r\n" . $truncated;
        $sink = fopen('php://temp', 'w+b');
        $protocol = new Protocol(false, $sink);
        $protocol->input($wire);
        try {
            $protocol->unpack($wire);
            self::fail('截断的 gzip 流必须报错');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('truncated', $e->getMessage());
        } finally {
            fclose($sink);
        }
    }

    public function testContentDecoderHandlesMultiLayerAndDeflate(): void
    {
        foreach (['gzip' => gzencode('abc'), 'deflate' => gzcompress('abc'), 'raw-deflate' => gzdeflate('abc')] as $name => $data) {
            $decoder = new ContentDecoder($name === 'gzip' ? 'gzip' : 'deflate');
            $decoded = '';
            foreach (str_split($data, 1) as $byte) {
                $decoded .= $decoder->push($byte);
            }
            $decoded .= $decoder->finish();
            self::assertSame('abc', $decoded, $name);
        }

        $decoder = new ContentDecoder('gzip, gzip');
        $data = gzencode(gzencode('nested'));
        self::assertSame('nested', $decoder->push($data) . $decoder->finish());
    }

    public function testDownloadUsesIndependentTempAndPreservesTargetOnFailure(): void
    {
        $dir = sys_get_temp_dir() . '/larmias-client-download-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $target = $dir . '/file.bin';
        file_put_contents($target, 'old');

        $client = new class extends HttpClient {
            public string $content = 'new';

            public bool $fail = false;

            public function request(string $url, array $options = []): ResponseInterface
            {
                fwrite($options['sink'], $this->content);
                if ($this->fail) {
                    throw new RuntimeException('network failed');
                }

                return new Response(200);
            }
        };

        $client->download('http://example.com', $target);
        self::assertSame('new', file_get_contents($target));

        $client->content = 'partial';
        $client->fail = true;
        try {
            $client->download('http://example.com', $target);
            self::fail('失败下载必须抛出异常');
        } catch (RuntimeException $e) {
            self::assertSame('network failed', $e->getMessage());
        }
        self::assertSame('new', file_get_contents($target), '失败时必须保留原文件');
        self::assertSame(['file.bin'], array_values(array_diff(scandir($dir), ['.', '..'])), '失败时必须只清理本次临时文件');

        unlink($target);
        rmdir($dir);
    }

    public function testCookieJarHostOnlyAndExplicitDomain(): void
    {
        $jar = new CookieJar();
        $jar->store([
            'host=1; Path=/',
            'host=2; Domain=example.com; Path=/',
            'admin=1; Path=/admin',
            'secure=1; Path=/; Secure',
            'expired=1; Path=/; Max-Age=-1',
        ], 'example.com', '/');

        self::assertSame('host=1; host=2; admin=1; secure=1', $jar->headerFor('example.com', '/admin', true));
        self::assertSame('host=1; host=2; secure=1', $jar->headerFor('example.com', '/other', true));
        self::assertSame('host=2', $jar->headerFor('sub.example.com', '/', true));
        self::assertSame('host=1; host=2', $jar->headerFor('example.com', '/', false));
        $jar->clear();
        self::assertSame('', $jar->headerFor('example.com', '/', true));
    }

    public function testSseParserHandlesLineEndingsBoundariesAndIds(): void
    {
        $parser = new StreamParser();
        $parser->push("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\n");
        $body = "id: 17\rdata: first\r\rdata: second\r\n\r\nid:\n\ndata: third\n\n";
        $events = [];
        foreach (str_split($body, 1) as $byte) {
            foreach ($parser->push($byte) as $event) {
                if ($event instanceof SseEvent) {
                    $events[] = [$event->getId(), $event->getData()];
                }
            }
        }

        self::assertSame([
            ['17', 'first'],
            ['17', 'second'],
            ['', 'third'],
        ], $events);
    }

    public function testSseParserRejectsOversizedEventBuffer(): void
    {
        $parser = new StreamParser();
        $parser->push("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SSE event buffer');
        $parser->push('data: ' . str_repeat('a', 1048576 + 16));
    }

    public function testRedirectUriResolutionAndMethodConversion(): void
    {
        $client = new class extends HttpClient {
            public function resolve(string $base, string $location): string
            {
                return $this->resolveRedirectUrl($base, $location);
            }

            public function redirect(Response $response, string $url, array $options): ?array
            {
                return $this->prepareRedirect($response, $url, $options, 0);
            }
        };

        $base = 'http://a/b/c/d;p?q';
        self::assertSame('http://a/b/g', $client->resolve($base, '../g'));
        self::assertSame('http://a/b/c/d;p?y', $client->resolve($base, '?y'));
        self::assertSame('http://a/b/c/d;p?q#s', $client->resolve($base, '#s'));
        self::assertSame('http://a/g', $client->resolve($base, '../../../g'));
        self::assertSame('http://g/x', $client->resolve($base, '//g/x'));

        $defaults = $client->getOptions();
        $redirect = new Response(302, ['Location' => '../target?x=1']);
        $next = $client->redirect($redirect, 'http://a/b/c/move', array_merge($defaults, [
            'allow_redirects' => true,
            'method' => 'POST',
            'body' => 'payload',
            'headers' => ['Content-Type' => 'text/plain', 'Content-Length' => '7', 'X-Keep' => '1'],
        ]));
        self::assertNotNull($next);
        self::assertSame('http://a/b/target?x=1', $next[0]);
        self::assertSame('GET', $next[1]['method']);
        self::assertSame('', $next[1]['body']);
        self::assertArrayNotHasKey('Content-Type', $next[1]['headers']);
        self::assertArrayHasKey('X-Keep', $next[1]['headers']);

        $put = $client->redirect(new Response(302, ['Location' => '/next']), 'http://a/move', array_merge($defaults, [
            'allow_redirects' => true,
            'method' => 'PUT',
            'body' => 'payload',
            'headers' => [],
        ]));
        self::assertSame('PUT', $put[1]['method']);
        self::assertSame('payload', $put[1]['body']);

        $head = $client->redirect(new Response(303, ['Location' => '/next']), 'http://a/move', array_merge($defaults, [
            'allow_redirects' => true,
            'method' => 'HEAD',
            'headers' => [],
        ]));
        self::assertSame('HEAD', $head[1]['method']);

        $delete = $client->redirect(new Response(303, ['Location' => '/next']), 'http://a/move', array_merge($defaults, [
            'allow_redirects' => true,
            'method' => 'DELETE',
            'body' => 'x',
            'headers' => [],
        ]));
        self::assertSame('GET', $delete[1]['method']);

        foreach ([307, 308] as $code) {
            $kept = $client->redirect(new Response($code, ['Location' => '/next']), 'http://a/move', array_merge($defaults, [
                'allow_redirects' => true,
                'method' => 'POST',
                'body' => 'payload',
                'headers' => [],
            ]));
            self::assertSame('POST', $kept[1]['method']);
            self::assertSame('payload', $kept[1]['body']);
        }

        $cross = $client->redirect(new Response(302, ['Location' => 'http://b/next']), 'http://a/move', array_merge($defaults, [
            'allow_redirects' => true,
            'method' => 'GET',
            'headers' => ['Authorization' => 'Bearer x', 'Cookie' => 'a=1', 'X-Keep' => '1'],
            'auth' => ['u', 'p'],
        ]));
        self::assertArrayNotHasKey('Authorization', $cross[1]['headers']);
        self::assertArrayNotHasKey('Cookie', $cross[1]['headers']);
        self::assertArrayHasKey('X-Keep', $cross[1]['headers']);
        self::assertNull($cross[1]['auth']);
    }

    public function testWebSocketFragmentResumesAfterTimeoutAndHandlesControls(): void
    {
        $client = new WebSocketClientStub();
        $client->bootForTest();
        $client->script = [
            Frame::create('hel', Frame::OPCODE_TEXT, false, false),
            null,
            Frame::ping('p'),
            Frame::create('lo', Frame::OPCODE_CONTINUATION, true, false),
        ];

        self::assertNull($client->recvMessage(['timeout' => 1]));
        $message = $client->recvMessage(['timeout' => 1]);
        self::assertInstanceOf(Frame::class, $message);
        self::assertSame('hello', $message->getPayload());
        self::assertTrue($message->isText());
        self::assertNotEmpty($client->timeouts);
        foreach ($client->timeouts as $timeout) {
            self::assertLessThanOrEqual(1.0, $timeout);
        }
        $client->destroy();
    }

    public function testWebSocketRejectsOversizedMessageAndClearsState(): void
    {
        $client = new WebSocketClientStub();
        $client->setOptions(['max_message_size' => 4]);
        $client->bootForTest();
        $errors = [];
        $client->on(Constants::EVENT_ERROR, static function (Throwable $e) use (&$errors): void {
            $errors[] = $e->getMessage();
        });
        $client->script = [
            Frame::create('abc', Frame::OPCODE_TEXT, false, false),
            Frame::create('def', Frame::OPCODE_CONTINUATION, true, false),
        ];

        self::assertNull($client->recvMessage(['timeout' => 1]));
        self::assertCount(1, $errors);
        self::assertStringContainsString('maximum size', $errors[0]);
        self::assertFalse($client->isHandshake());
    }

    public function testAsyncTcpCleanupDoesNotRenenterOnSendFailure(): void
    {
        $socket = new ClientFakeSocket();
        $socket->sendResults = [false];
        $loop = new ClientFakeEventLoop();
        $connection = new AsyncConnection($loop, $socket, false);
        $client = new AsyncCleanupTcpClientStub();
        $client->bootForTest($socket, $connection, [['data' => 'hello', 'rawData' => true]]);

        self::assertTrue($client->destroy(true));
        self::assertFalse($client->isAsync());
    }

    public function testWebSocketUnexpectedContinuationFailsProtocolAndCloses(): void
    {
        $client = new WebSocketClientStub();
        $client->bootForTest();
        $errors = [];
        $client->on(Constants::EVENT_ERROR, static function (Throwable $e) use (&$errors): void {
            $errors[] = $e->getMessage();
        });
        $client->script = [
            Frame::create('bad', Frame::OPCODE_CONTINUATION, true, false),
        ];

        self::assertNull($client->recvMessage(['timeout' => 1]));
        self::assertCount(1, $errors);
        self::assertStringContainsString('unexpected continuation', $errors[0]);
        self::assertFalse($client->isHandshake());
        self::assertNull($client->getClient());
    }

    public function testAsyncConnectionDistinguishesEagainAndFatalWrite(): void
    {
        $loop = new ClientFakeEventLoop();
        $socket = new ClientFakeSocket();
        $connection = new AsyncConnection($loop, $socket, false);

        // 暂时不可写：缓冲后返回 false，不抛异常
        $socket->sendResults = [0];
        self::assertFalse($connection->send('hello'));
        self::assertTrue($connection->hasPendingWrites());
        $socket->sendResults = [0];
        $connection->onWrite();
        self::assertTrue($connection->isConnected());
        self::assertTrue($connection->hasPendingWrites());

        // 写恢复后刷空缓冲
        $socket->sendResults = [5];
        $connection->onWrite();
        self::assertFalse($connection->hasPendingWrites());
        self::assertSame(0, $loop->writableCount());

        // 不可恢复错误：返回 false 时抛明确异常
        $socket->sendResults = [false];
        try {
            $connection->send('boom');
            self::fail('写入失败必须抛出异常');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to write', $e->getMessage());
        }

        // onWrite 写失败：error 事件只触发一次并关闭连接
        $errors = 0;
        $connection->on(AsyncConnectionInterface::ON_DATA, static fn () => null);
        $connection->on(AsyncConnection::ON_ERROR, static function () use (&$errors): void {
            ++$errors;
        });
        $socket->sendResults = [0];
        $connection->send('again');
        $socket->sendResults = [false];
        $connection->onWrite();
        self::assertSame(1, $errors);
        self::assertFalse($connection->isConnected());
    }

    public function testTcpAsyncSendPacksBeforeEnqueue(): void
    {
        $socket = new ClientFakeSocket();
        $client = new AsyncPackTcpClientStub($socket);
        $client->bootAsyncQueue();
        $client->setOptions(['protocol' => FrameProtocol::class]);

        self::assertSame(strlen((new FrameProtocol())->pack('hi')), $client->asyncSendPublic('hi'));
        $queued = $client->dequeueSendOption();
        self::assertSame((new FrameProtocol())->pack('hi'), $queued['data']);
        self::assertTrue($queued['rawData']);

        $client->setOptions(['protocol' => FailingProtocol::class]);
        self::assertFalse($client->asyncSendPublic('hi'));
        self::assertNull($client->dequeueSendOption(), '打包失败不能入队');
        $client->destroy();
    }
}

class WebSocketClientStub extends WebSocketClient
{
    public array $script = [];

    public array $timeouts = [];

    public function bootForTest(): void
    {
        $this->client = new TcpClient();
        $this->isHandshake = true;
    }

    public function recv(array $options = []): ?Frame
    {
        $this->timeouts[] = isset($options['timeout']) ? (float) $options['timeout'] : null;
        if ($this->script === []) {
            return null;
        }
        $frame = array_shift($this->script);
        if (! $frame instanceof Frame) {
            return null;
        }
        $this->fireEvent(Constants::EVENT_DATA, $frame);
        return $frame;
    }
}

class AsyncPackTcpClientStub extends TcpClient
{
    public function __construct(private SocketInterface $fakeSocket)
    {
        parent::__construct();
        $this->socket = $fakeSocket;
    }

    public function __destruct()
    {
        // 桩 socket 无需真实销毁
    }

    public function bootAsyncQueue(): void
    {
        $this->sendQueue = new SplQueue();
    }

    public function asyncSendPublic(string $data): false|int
    {
        return $this->asyncSend($data);
    }

    public function dequeueSendOption(): ?array
    {
        return $this->sendQueue->isEmpty() ? null : $this->sendQueue->dequeue();
    }
}

class AsyncCleanupTcpClientStub extends TcpClient
{
    public function __construct()
    {
        parent::__construct(['async' => false, 'protocol' => null]);
    }

    public function bootForTest(SocketInterface $socket, AsyncConnection $connection, array $queued): void
    {
        $this->socket = $socket;
        $this->asyncConn = $connection;
        $this->sendQueue = new SplQueue();
        foreach ($queued as $item) {
            $this->sendQueue->enqueue($item);
        }
    }
}

class FailingProtocol implements ProtocolInterface
{
    public function input(mixed $data): int
    {
        return 0;
    }

    public function pack(mixed $data): string
    {
        throw new RuntimeException('pack failed');
    }

    public function unpack(string $data): mixed
    {
        return $data;
    }
}

class ClientFakeSocket implements SocketInterface
{
    public array $sendResults = [];

    public bool $connected = true;

    public bool $closed = false;

    public function connect(string $host, int $port, float $timeout = 0): bool
    {
        return $this->connected;
    }

    public function setOptions(array $options = []): SocketInterface
    {
        return $this;
    }

    public function send(mixed $data): false|int
    {
        $result = array_shift($this->sendResults);
        if ($result === null) {
            return strlen((string) $data);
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

class ClientFakeEventLoop implements EventLoopInterface
{
    private int $writable = 0;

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
        ++$this->writable;
        return true;
    }

    public function offWritable($stream): bool
    {
        --$this->writable;
        return true;
    }

    public function writableCount(): int
    {
        return $this->writable;
    }

    public function run(): void
    {
    }

    public function stop(): void
    {
    }
}
