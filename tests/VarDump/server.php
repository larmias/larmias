<?php

/** @var ApplicationInterface $app */

use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Kernel;
use Larmias\Engine\EngineConfig;
use Larmias\HttpServer\Routing\Router;
use Larmias\HttpServer\Server as HttpServer;
use Larmias\Contracts\Http\OnRequestInterface;

$app = require __DIR__ . '/../app.php';

$kernel = new Kernel($app->getContainer());

$kernel->setConfig(EngineConfig::build(config: [
    'driver' => \Larmias\Engine\Swoole\Driver::class,
    'workers' => [
        [
            'name' => 'http',
            'type' => WorkerType::HTTP_SERVER,
            'host' => '0.0.0.0',
            'port' => \Larmias\Support\env('HTTP_SERVER_PORT', 9601),
            'settings' => [
                'worker_num' => 1,
                'open_heartbeat_check' => true,
                'heartbeat_check_interval' => 1,
                'heartbeat_idle_time' => 3,
                'heartbeat_ignore_processing' => true,
            ],
            'callbacks' => [
                Event::ON_REQUEST => [HttpServer::class, OnRequestInterface::ON_REQUEST],
            ]
        ],
    ],
    'settings' => [
        // \Larmias\Engine\Constants::OPTION_EVENT_LOOP_CLASS => \Larmias\Engine\WorkerMan\EventDriver\Select::class,
    ],
    'callbacks' => [
        Event::ON_WORKER_START => function () {
            Router::get('/', function () {
                \Symfony\Component\VarDumper\VarDumper::dump('hello,world');
                dump('hello,world!');
            });
        }
    ],
]));

$kernel->run();