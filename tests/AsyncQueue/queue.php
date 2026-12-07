<?php

use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\EngineConfig;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Kernel;

/** @var ApplicationInterface $app */
$app = require __DIR__ . '/../app.php';

$kernel = new Kernel($app->getContainer());

$kernel->setConfig(EngineConfig::build([
    'driver' => \Larmias\Engine\Swoole\Driver::class,
    'workers' => [
        [
            'name' => 'queue',
            'type' => WorkerType::WORKER_PROCESS,
            'callbacks' => [
                Event::ON_WORKER_HANDLE => [\Larmias\AsyncQueue\Process\ConsumerProcess::class, 'onWorkerHandle'],
            ],
        ],
    ],
    'settings' => [
        'max_wait_time' => 0,
        \Larmias\Engine\Constants::OPTION_LOG_DEBUG => true,
    ]
]));

$kernel->run();