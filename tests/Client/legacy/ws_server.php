<?php

use Larmias\Contracts\WebSocket\ConnectionInterface;
use Larmias\Contracts\WebSocket\FrameInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Kernel;
use Larmias\Engine\WorkerConfig;
use function Larmias\Support\println;

$app = require __DIR__ . '/../app.php';

Kernel::make($app->getContainer())->setDriver(\Larmias\Engine\Swoole\Driver::class, [
    'event_loop_class' => \Workerman\Events\Fiber::class,
])
    ->addWorker(WorkerConfig::build()
        ->setType(WorkerType::WEBSOCKET_SERVER)
        ->setHost('0.0.0.0')
        ->setPort(9901)
        ->setCallbacks([
            Event::ON_OPEN => function (ConnectionInterface $connection) {
                println('【%d】客户端连接', $connection->getId());
            },
            Event::ON_MESSAGE => function (ConnectionInterface $connection, FrameInterface $frame) {
                println('【%d】接收到客户端数据: %s', $connection->getId(), $frame->getData());
            },
            Event::ON_CLOSE => function (ConnectionInterface $connection) {
                println('【%d】新客户端关闭连接', $connection->getId());
            }
        ])
    )
    ->run();