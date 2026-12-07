<?php

declare(strict_types=1);

use function Larmias\Support\env;

return [
    'default' => 'mysql',
    'connections' => [
        'mysql' => [
            'type' => env('DB_CONNECTION', 'mysql'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int)env('DB_PORT', 3306),
            'username' => env('DB_USERNAME', 'test'),
            'password' => env('DB_PASSWORD', ''),
            'database' => env('DB_DATABASE', 'larmias'),
            'charset' => 'utf8mb4',
            'dsn' => '',
            'socket' => '',
            'options' => [],
            'prefix' => env('DB_PREFIX', ''),
            'pool' => [
                'min_active' => 1,
                'max_active' => 10,
                'wait_timeout' => 3.0,
                'heartbeat' => 2.0,
                'max_idle_time' => 60.0,
                'max_lifetime' => 0.0,
            ]
        ],
        'sqlite' => [
            'type' => env('DB2_CONNECTION', 'sqlite'),
            'username' => env('DB2_USERNAME', ''),
            'password' => env('DB2_PASSWORD', ''),
            'database' => env('DB2_DATABASE', ''),
            'options' => [],
            'prefix' => env('DB2_PREFIX', ''),
            'pool' => [
                'min_active' => 1,
                'max_active' => 10,
                'wait_timeout' => 3.0,
                'heartbeat' => 2.0,
                'max_idle_time' => 60.0,
                'max_lifetime' => 0.0,
            ]
        ]
    ]
];