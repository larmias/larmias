<?php

declare(strict_types=1);

/**
 * 真实 Swoole 事件循环下的 TcpClient 异步验证。
 * 运行：swoole-cli tests/Client/verify_tcp_client_swoole.php
 */

require __DIR__ . '/../../vendor/autoload.php';

use Larmias\Client\Constants;
use Larmias\Client\Runtime;
use Larmias\Client\TcpClient;
use Larmias\Engine\Swoole\EventLoop;
use Larmias\Engine\Swoole\Timer;

$failed = false;
function check(bool $ok, string $message): void
{
    global $failed;
    echo ($ok ? '[OK]   ' : '[FAIL] ') . $message . PHP_EOL;
    $failed = $failed || !$ok;
}

$loop = new EventLoop();
$timer = new Timer();
Runtime::setEventLoop($loop);
Runtime::setTimer($timer);
Runtime::setCoroutine(null);

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    throw new RuntimeException($errstr);
}
stream_set_blocking($server, false);
$address = explode(':', stream_socket_get_name($server, false));
$port = (int)end($address);
$peers = [];

$loop->onReadable($server, function ($stream) use ($loop, &$peers): void {
    $conn = @stream_socket_accept($stream, 0);
    if ($conn === false) {
        return;
    }
    stream_set_blocking($conn, false);
    $peers[(int)$conn] = $conn;
    $loop->onReadable($conn, function ($client) use ($loop, &$peers): void {
        $data = @fread($client, 8192);
        if ($data === false || $data === '') {
            $loop->offReadable($client);
            fclose($client);
            unset($peers[(int)$client]);
            return;
        }
        fwrite($client, $data);
    });
});

$client = new TcpClient([
    'host' => '127.0.0.1',
    'port' => $port,
    'timeout' => 1,
    'async' => true,
    'protocol' => null,
]);
check($client->connect(), '真实事件循环下异步连接建立');

$received = [];
$client->on(Constants::EVENT_DATA, function (mixed $data) use (&$received): void {
    $received[] = $data;
});
check($client->send('first') === 5 && $client->send('second') === 6, '异步连续 send 成功');

$timer->after(300, function () use (&$received, $client, $loop, $timer, $server, &$peers): void {
    // 无协议时 TCP 允许粘包，校验两条数据都到达且顺序正确
    check(implode('', $received) === 'firstsecond', '异步两条消息均被服务端回显并按序收到');

    $closed = null;
    $client->recv(['success' => function (mixed $data) use (&$closed): void {
        $closed = $data;
    }]);
    $client->close();
    check($closed === false, '真实事件循环下 close 唤醒挂起 recv');

    $client->connect();
    $expired = [];
    for ($i = 0; $i < 4; $i++) {
        $client->recv(['timeout' => 0.01, 'success' => function ($data) use (&$expired): void {
            $expired[] = $data;
        }]);
    }
    $timer->after(100, function () use ($client, $timer, $loop, &$peers, &$expired): void {
        $pending = new ReflectionProperty($client, 'eventQueue');
        check($expired === [false, false, false, false] && count($pending->getValue($client)) === 0, '四次超时均回调一次且等待队列为空');
        $client->recv(['timeout' => 1, 'success' => function ($data) use ($loop, &$peers): void {
            check($data === 'after-timeout', '超时后的首次 recv 收到完整回显');
            foreach ($peers as $peer) {
                $loop->offReadable($peer);
                fclose($peer);
            }
            $peers = [];
        }]);
        $client->send('after-timeout');
    });

    $sendTimer = (new ReflectionProperty($client, 'sendTimerId'))->getValue($client);
    $closes = 0;
    $client->on(Constants::EVENT_CLOSE, function () use (&$closes): void {
        $closes++;
    });
    $timer->after(350, function () use ($client, $loop, $server, $timer, $sendTimer, &$closes): void {
        check($closes === 1 && !$client->isConnected() && !\Swoole\Timer::exists($sendTimer), '对端关闭只通知一次并释放发送定时器');
        $client->destroy();
        $loop->offReadable($server);
        fclose($server);
        $timer->clear();
        $loop->stop();
    });
});

$loop->run();
exit($failed ? 1 : 0);
