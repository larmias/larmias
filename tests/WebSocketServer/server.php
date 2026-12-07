<?php

use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Kernel;
use Larmias\Engine\Support\EventBuilder;
use Larmias\Engine\WorkerConfig;
use Larmias\HttpServer\Contracts\ResponseInterface;
use Larmias\HttpServer\Routing\Router;
use Larmias\HttpServer\Server as HttpServer;
use Larmias\WebSocketServer\Contracts\EventInterface;
use Larmias\WebSocketServer\Server as WebSocketServer;
use Larmias\WebSocketServer\SocketIO\IO;
use Larmias\WebSocketServer\SocketIO\Socket;
use function Larmias\Support\println;

/** @var ApplicationInterface $app */
$app = require __DIR__ . '/../app.php';

Kernel::make($app->getContainer())->setDriver(\Larmias\Engine\Swoole\Driver::class)
    ->addWorker(WorkerConfig::build()
        ->setType(WorkerType::HTTP_SERVER)
        ->setHost('0.0.0.0')
        ->setPort(9601)
        ->setCallbacks(
            EventBuilder::fromClass(HttpServer::class)
                ->on(Event::ON_WORKER_START, function () {
                    Router::get('/', function (ResponseInterface $resp) {
                        return $resp->html(file_get_contents(__DIR__ . '/index.html'));
                    });
                })
                ->build()
        )
    )->addWorker(WorkerConfig::build()
        ->setType(WorkerType::WEBSOCKET_SERVER)
        ->setHost('0.0.0.0')
        ->setPort(9602)
        ->setCallbacks(
            EventBuilder::fromClass(WebSocketServer::class)
                ->on(Event::ON_WORKER_START, function () {
                    $io = IO::of();
                    $io->on(EventInterface::ON_CONNECT, function (Socket $socket) {
                        println('新客户连接:' . $socket->getSid());
                    });

                    $io->on('joinRoom', function (Socket $socket, mixed $data) {
                        $socket->join($data);
                    });

                    $io->on(EventInterface::ON_DISCONNECT, function (Socket $socket) {
                        println('客户断开连接:' . $socket->getSid());
                    });
                })
                ->build()
        )
    )->run();