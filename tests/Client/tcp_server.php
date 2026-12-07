<?php

use Larmias\Contracts\Tcp\ConnectionInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Kernel;
use Larmias\Engine\WorkerConfig;
use function Larmias\Support\println;

$app = require __DIR__ . '/../app.php';

Kernel::make($app->getContainer())->setDriver(\Larmias\Engine\WorkerMan\Driver::class, [
    'event_loop_class' => \Workerman\Events\Fiber::class,
])
    ->addWorker(WorkerConfig::build()
        ->setType(WorkerType::TCP_SERVER)
        ->setHost('0.0.0.0')
        ->setPort(9901)
        ->setSettings([
            \Larmias\Engine\Constants::OPTION_PROTOCOL => \LarmiasTest\Client\CustomProtocol::class,
        ])
        ->setCallbacks([
            Event::ON_CONNECT => function (ConnectionInterface $connection) {
                println('【%d】客户端连接', $connection->getId());
            },
            Event::ON_RECEIVE => function (ConnectionInterface $connection, mixed $data) {
                println('【%d】客户端消息：%s', $connection->getId(), $data);
                if ($data === 'sleep') {
                    sleep(3);
                }
                $connection->send($data);
            },
            Event::ON_CLOSE => function (ConnectionInterface $connection) {
                println('【%d】新客户端关闭连接', $connection->getId());
            }
        ])
    )
    ->run();