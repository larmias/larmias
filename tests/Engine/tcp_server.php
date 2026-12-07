<?php

use Larmias\Contracts\Tcp\ConnectionInterface;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Kernel;
use Larmias\Engine\WorkerConfig;

$app = require __DIR__ . '/../app.php';

Kernel::make($app->getContainer())->setDriver(\Larmias\Engine\Swoole\Driver::class)
    ->addWorker(WorkerConfig::build()
        ->setType(WorkerType::TCP_SERVER)
        ->setHost('0.0.0.0')
        ->setPort(9901)
        ->setCallbacks([
            \Larmias\Engine\Constants\Event::ON_RECEIVE => function (ConnectionInterface $conn, mixed $data) {
                var_dump($data);
            }
        ])
    )
    ->run();