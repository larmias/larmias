<?php

$app = require __DIR__ . '/../app.php';

\Larmias\Framework\run(function () {
    $client = new \Larmias\Client\TcpClient([
        'host' => '127.0.0.1',
        'port' => 9901,
        'ping_interval' => 0,
        'ping_data' => 'PING',
        'pong_data' => 'PONG',
        'ping_handler' => null,
        'auto_connect' => true,
        'break_reconnect' => true,
        'sync_notify' => true,
        'timeout' => 3,
        'event' => [],
        'async' => true,
        'protocol' => \LarmiasTest\Client\CustomProtocol::class,
    ]);

    echo "TCP Client 已连接到服务端 127.0.0.1:9901" . PHP_EOL;
    echo "输入消息并按回车发送，输入 'quit' 或 'exit' 退出" . PHP_EOL;
    echo "----------------------------------------" . PHP_EOL;

    stream_set_blocking(STDIN, false);
    stream_set_read_buffer(STDIN, 0);

    \Larmias\Engine\EventLoop::onReadable(STDIN, function ($stdin) use ($client) {
        $input = fread($stdin, 8192);
        if ($input === false) {
            return;
        }

        $input = trim($input);
        if ($input === 'quit' || $input === 'exit') {
            echo "正在断开连接..." . PHP_EOL;
            $client->close();
            return;
        }

        if ($input === '') {
            return;
        }

        $result = $client->send($input);
        if ($result === false) {
            echo "发送失败" . PHP_EOL;
        } else {
            echo "已发送: " . $input . PHP_EOL;
        }
        $client->recv(['success' => function ($data) use ($input) {
            if ($input == 'sleep') {
                var_dump(1 . $data);
            } else {
                var_dump(2 . $data);
            }
        }]);

//        var_dump($client->recv());
//        var_dump('接收到了数据');
    });
}, [
    'driver' => Larmias\Engine\WorkerMan\Driver::class,
    'settings' => [
        'event_loop_class' => \Workerman\Events\Fiber::class,
    ]
]);