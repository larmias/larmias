<?php

declare(strict_types=1);

return [
    'driver' => \Larmias\Engine\Swoole\Driver::class,
    'settings' => [
        \Larmias\Engine\Constants::OPTION_EVENT_LOOP_CLASS => \Workerman\Events\Fiber::class,
        'pid_file' => dirname(__DIR__) . '/runtime/larmias.pid',
        'log_file' => dirname(__DIR__) . '/runtime/larmias.log',
    ],
];