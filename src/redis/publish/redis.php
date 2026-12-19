<?php

declare(strict_types=1);

use function Larmias\Support\env;

$connection = [
    'host' => '127.0.0.1',
    'port' => 6379,
    'auth' => null,
    'db' => 0,
    // 读取超时可按用途配置；默认连接也支持长时间阻塞的命令。
    'timeout' => 3.0,
    'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 0.0),
    'options' => [],
    'pool' => [
        'min_active' => 1,
        'max_active' => 10,
        'wait_timeout' => 3.0,
        'heartbeat' => 60.0,
        'max_idle_time' => 60.0,
        'max_lifetime' => 0.0,
    ],
];

return [
    'default' => env('REDIS_CONNECTION', 'default'),
    'connections' => [
        'default' => $connection,
        'blocking' => array_replace($connection, ['read_timeout' => -1.0]),
    ],
];
