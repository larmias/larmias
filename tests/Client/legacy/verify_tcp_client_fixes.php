<?php

declare(strict_types=1);

/**
 * TcpClient 收发与异步逻辑回归验证（不依赖外部服务）。
 * 运行：php tests/Client/verify_tcp_client_fixes.php
 */

require __DIR__ . '/../../vendor/autoload.php';

use Larmias\Client\AsyncConnection;
use Larmias\Client\Runtime;
use Larmias\Client\Socket;
use Larmias\Client\TcpClient;
use Larmias\Contracts\Client\SocketInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TimerInterface;

$GLOBALS['failed'] = false;

function check(bool $ok, string $message): void
{
    echo ($ok ? '[OK]   ' : '[FAIL] ') . $message . PHP_EOL;
    if (!$ok) {
        $GLOBALS['failed'] = true;
    }
}

function listen(): array
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($server === false) {
        throw new RuntimeException($errstr);
    }
    $address = explode(':', stream_socket_get_name($server, false));
    return [$server, '127.0.0.1', (int)end($address)];
}

function readAvailable($stream, float $timeout = 1.0): string
{
    $data = '';
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $read = [$stream];
        $write = null;
        $except = null;
        if (stream_select($read, $write, $except, 0, 50000) > 0) {
            $chunk = fread($stream, 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
    }
    return $data;
}

/** 模拟每次只能写入 2 字节的 socket */
class PartialWriteSocket extends Socket
{
    public array $chunks = [];

    public function send(mixed $data): int|false
    {
        $part = substr($data, 0, 2);
        $this->chunks[] = $part;
        return strlen($part);
    }

    public function recv(int $length = 65535): string|false
    {
        return false;
    }

    public function isConnected(): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }
}

class PartialWriteClient extends TcpClient
{
    public function __construct(public PartialWriteSocket $testSocket, array $options = [])
    {
        parent::__construct($options);
    }

    protected function createSocket(): SocketInterface
    {
        return $this->testSocket;
    }
}

class LimitedSocket extends Socket
{
    public function send(mixed $data): int|false
    {
        return parent::send(substr($data, 0, 2));
    }
}

class FakeEventLoop implements EventLoopInterface
{
    public array $read = [];
    public array $write = [];

    public function onReadable($stream, callable $func): bool
    {
        $this->read[(int)$stream] = $func;
        return true;
    }

    public function offReadable($stream): bool
    {
        unset($this->read[(int)$stream]);
        return true;
    }

    public function onWritable($stream, callable $func): bool
    {
        $this->write[(int)$stream] = $func;
        return true;
    }

    public function offWritable($stream): bool
    {
        unset($this->write[(int)$stream]);
        return true;
    }

    public function run(): void
    {
    }

    public function stop(): void
    {
    }
}

class FakeTimer implements TimerInterface
{
    public array $tasks = [];
    public array $deleted = [];
    private int $nextId = 1;

    public function tick(int $duration, callable $func, array $args = []): int
    {
        $id = $this->nextId++;
        $this->tasks[$id] = $func;
        return $id;
    }

    public function after(int $duration, callable $func, array $args = []): int
    {
        return $this->tick($duration, $func, $args);
    }

    public function sleep(float $seconds): void
    {
        usleep((int)($seconds * 1000000));
    }

    public function del(int $timerId): bool
    {
        $this->deleted[] = $timerId;
        unset($this->tasks[$timerId]);
        return true;
    }

    public function clear(): bool
    {
        $this->tasks = [];
        return true;
    }
}

// 1. 部分写不能重复发送
$socket = new PartialWriteSocket();
$client = new PartialWriteClient($socket, ['protocol' => null]);
$written = $client->send('abcdefgh');
check($written === 8 && implode('', $socket->chunks) === 'abcdefgh', '同步 send 部分写不重复发包');

// 2. 对端关闭后 recv 必须立即返回 false
[$server, $host, $port] = listen();
$client = new TcpClient(['host' => $host, 'port' => $port, 'timeout' => 1, 'recv_timeout' => 1]);
check($client->connect(), '同步连接建立');
$peer = stream_socket_accept($server, 1);
fclose($peer);
$start = microtime(true);
$result = $client->recv();
check($result === false && microtime(true) - $start < 0.5, '同步 recv 识别 EOF 并立即返回 false');
$client->close();
fclose($server);

[$server, $host, $port] = listen();
$client = new TcpClient(['host' => $host, 'port' => $port, 'rw_timeout' => 0.4]);
$client->connect();
$peer = stream_socket_accept($server, 1);
$start = hrtime(true);
$result = $client->recv(['timeout' => 0.05]);
$elapsed = (hrtime(true) - $start) / 1e6;
check($result === false && $elapsed >= 30 && $elapsed < 250, sprintf('50 ms recv deadline: %.1f ms', $elapsed));
fwrite($peer, 'later');
check($client->recv() === 'later', 'timeout preserves connection');
$client->destroy();
fclose($peer);
fclose($server);

// 3. 有协议时对端关闭也不能死等
[$server, $host, $port] = listen();
$client = new TcpClient([
    'host' => $host,
    'port' => $port,
    'timeout' => 1,
    'recv_timeout' => 1,
    'protocol' => \LarmiasTest\Client\CustomProtocol::class,
]);
$client->connect();
$peer = stream_socket_accept($server, 1);
fclose($peer);
$start = microtime(true);
$result = $client->recv();
check($result === false && microtime(true) - $start < 0.5, '协议模式下 recv 识别 EOF');
$client->close();
fclose($server);

// 4. 异步：连续发送两条消息无需等待对端回包
[$server, $host, $port] = listen();
$loop = new FakeEventLoop();
$timer = new FakeTimer();
Runtime::setEventLoop($loop);
Runtime::setTimer($timer);
Runtime::setCoroutine(null);

$client = new TcpClient(['host' => $host, 'port' => $port, 'timeout' => 1, 'async' => true, 'protocol' => null]);
check($client->connect(), '异步连接建立');
$peer = stream_socket_accept($server, 1);
stream_set_blocking($peer, false);
check($client->send('A') === 1 && $client->send('B') === 1, '异步 send 连续入队');
check(readAvailable($peer) === 'AB', '异步连续发送不被回包门控阻塞');

$compressed = new class implements \Larmias\Contracts\ProtocolInterface {
    public function pack(mixed $data): string
    {
        return gzdeflate($data);
    }
    public function unpack(string $data): mixed
    {
        return gzinflate($data);
    }
    public function input(mixed $data): int
    {
        return strlen($data);
    }
};
$client->setOptions(['protocol' => $compressed::class]);
$a = str_repeat('A', 100);
$b = str_repeat('B', 100);
$client->send($a);
$client->send($b);
$wire = readAvailable($peer);
check($wire === gzdeflate($a) . gzdeflate($b), sprintf('compressed frames: %d bytes received', strlen($wire)));

$limited = new class(['host' => $host, 'port' => $port, 'async' => true, 'protocol' => \Larmias\Codec\Protocol\FrameProtocol::class]) extends TcpClient {
    protected function createSocket(): SocketInterface
    {
        return new LimitedSocket();
    }
};
$limited->connect();
$receiver = stream_socket_accept($server, 1);
stream_set_blocking($receiver, false);
$limited->send('X');
$limited->send('Y');
$frame = new \Larmias\Codec\Protocol\FrameProtocol();
for ($i = 0; $i < 10 && $loop->write; $i++) {
    foreach ($loop->write as $writable) {
        $writable();
    }
}
check(readAvailable($receiver, 0.1) === $frame->pack('X') . $frame->pack('Y') && !$loop->write, 'expanded frames drain once in wire order');
$limited->destroy();
fclose($receiver);

// 5. AsyncConnection::connect 使用传入的 host/port
[$server2, $host2, $port2] = listen();
$conn = AsyncConnection::make($loop);
check($conn->connect($host2, $port2, 1), 'AsyncConnection::connect 使用传入参数');
$conn->close();
fclose($server2);

// 6. 关闭时唤醒挂起的 recv，并释放定时器/事件监听
$data = null;
$client->recv(['success' => function (mixed $value) use (&$data): void {
    $data = $value;
}]);
$client->close();
check($data === false, '异步 close 唤醒挂起的 recv');
check(count($timer->deleted) > 0, '异步 close 释放定时器');
check(empty($loop->read) && empty($loop->write), '异步 close 注销事件监听');

Runtime::setEventLoop(null);
Runtime::setTimer(null);
fclose($peer);
fclose($server);

exit($GLOBALS['failed'] ? 1 : 0);
