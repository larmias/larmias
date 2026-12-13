<?php

use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\EngineConfig;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Kernel;
use Larmias\SharedMemory\Server as SharedMemoryServer;

/** @var ApplicationInterface $app */
$app = require __DIR__ . '/../app.php';

// 与应用真实启动流程一致：加载 config 并注册 provider（SharedMemory\Server 依赖它们才能从容器解析）
$app->initialize();

$kernel = new Kernel($app->getContainer());

$kernel->setConfig(EngineConfig::build([
    'driver' => \Larmias\Engine\WorkerMan\Driver::class,
    'workers' => [
        [
            'name' => 'tcp',
            'type' => WorkerType::TCP_SERVER,
            'host' => '0.0.0.0',
            'port' => 2000,
            'settings' => [
                'worker_num' => 1,
                'auth_password' => '123456',
                'console_output' => true,
                // WorkerMan 驱动要求协议类提供静态 input/decode/encode，使用内置 Frame 协议
                \Larmias\Engine\Constants::OPTION_PROTOCOL => \Workerman\Protocols\Frame::class,
            ],
            'callbacks' => [
                Event::ON_WORKER_START => [SharedMemoryServer::class, 'onWorkerStart'],
                Event::ON_CONNECT => [SharedMemoryServer::class, 'onConnect'],
                Event::ON_RECEIVE => [SharedMemoryServer::class, 'onReceive'],
                Event::ON_CLOSE => [SharedMemoryServer::class, 'onClose'],
                Event::ON_WORKER_STOP => [SharedMemoryServer::class, 'onWorkerStop'],
            ]
        ]
    ],
    'settings' => [
//        \Larmias\Engine\Constants::OPTION_EVENT_LOOP_CLASS => \Workerman\Events\Fiber::class,
    ],
    'callbacks' => [
        Event::ON_WORKER_START => function () {

        }
    ],
]));

$kernel->run();