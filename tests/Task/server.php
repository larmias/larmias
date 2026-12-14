<?php

declare(strict_types=1);

use Larmias\Client\Providers\ClientServiceProvider;
use Larmias\Codec\Protocol\FrameProtocol;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Constants;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\EngineConfig;
use Larmias\Engine\Kernel;
use Larmias\Engine\Swoole\Driver;
use Larmias\SharedMemory\Server as SharedMemoryServer;
use Larmias\Task\Process\TaskProcess;
use Larmias\Task\Providers\TaskServiceProvider;

/** @var ApplicationInterface $app */
$app = require __DIR__ . '/../app.php';

// 手动注册任务与客户端服务，并完成应用初始化（注册 task 命令）
$app->register(ClientServiceProvider::class);
$app->register(TaskServiceProvider::class);
$app->initialize();

$kernel = new Kernel($app->getContainer());

$kernel->setConfig(EngineConfig::build([
    'driver' => Driver::class,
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
                // 'protocol' => \Workerman\Protocols\Frame::class,
                'protocol' => FrameProtocol::class,
            ],
            'callbacks' => [
                Event::ON_WORKER_START => [SharedMemoryServer::class, 'onWorkerStart'],
                Event::ON_CONNECT => [SharedMemoryServer::class, 'onConnect'],
                Event::ON_RECEIVE => [SharedMemoryServer::class, 'onReceive'],
                Event::ON_CLOSE => [SharedMemoryServer::class, 'onClose'],
            ],
        ],
        [
            'name' => 'taskProcess',
            'type' => WorkerType::WORKER_PROCESS,
            'settings' => [
                'worker_num' => 1,
            ],
            'callbacks' => [
                Event::ON_WORKER_START => [TaskProcess::class, 'onWorkerStart'],
            ],
        ],
    ],
    'settings' => [
        Constants::OPTION_MAX_WAIT_TIME => 0,
        Constants::OPTION_STOP_WAIT_TIME => 0,
    ],
    'callbacks' => [
        Event::ON_WORKER_START => function () {
        },
    ],
]));

$kernel->run();
