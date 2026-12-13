<?php

declare(strict_types=1);

use Larmias\Codec\Protocol\FrameProtocol;

return [
    'client' => [
        'host' => '127.0.0.1',
        'port' => 2000,
        'timeout' => 3,
        'event' => [],
        'async' => false,
        'ping_interval' => 30000,
        'auto_connect' => true,
        'break_reconnect' => true,
        'password' => '',
        'select' => 'default',
        'recv_timeout' => 3.0,
        'protocol' => FrameProtocol::class,
        // 使用连接池（Client 门面 / ClientFactory::makeProxy()）时的池配置
        'pool' => [
            'min_active' => 1,
            'max_active' => 10,
            'wait_timeout' => 3.0,
            'heartbeat' => 0.0,
            'max_idle_time' => 60.0,
            'max_lifetime' => 0.0,
        ],
    ]
];