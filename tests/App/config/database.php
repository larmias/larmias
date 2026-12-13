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
            'type' => env('DB_SQLITE_CONNECTION', 'sqlite'),
            'username' => env('DB_SQLITE_USERNAME', ''),
            'password' => env('DB_SQLITE_PASSWORD', ''),
            'database' => env('DB_SQLITE_DATABASE', ''),
            'options' => [],
            'prefix' => env('DB_SQLITE_PREFIX', ''),
            'pool' => [
                'min_active' => 1,
                'max_active' => 10,
                'wait_timeout' => 3.0,
                'heartbeat' => 2.0,
                'max_idle_time' => 60.0,
                'max_lifetime' => 0.0,
            ]
        ],
        'pgsql' => [
            'type' => 'pgsql',
            'host' => env('DB_PGSQL_HOST', '127.0.0.1'),
            'port' => (int)env('DB_PGSQL_PORT', 5432),
            'username' => env('DB_PGSQL_USERNAME', 'postgres'),
            'password' => env('DB_PGSQL_PASSWORD', ''),
            'database' => env('DB_PGSQL_DATABASE', 'postgres'),
            'schema' => env('DB_PGSQL_SCHEMA', 'public'),
            'charset' => env('DB_PGSQL_CHARSET', 'utf8'),
            'dsn' => '',
            'options' => [],
            'prefix' => env('DB_PGSQL_PREFIX', ''),
            'retry_times' => 1,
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