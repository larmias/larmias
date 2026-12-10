<?php

declare(strict_types=1);

use function Larmias\Support\env;

return [
    'default' => env('QUEUE_DRIVER', 'redis'),
    'queues' => [
        'redis' => [
            'driver' => \Larmias\AsyncQueue\Driver\Redis::class,
            // redis name
            'redis_name' => env('QUEUE_REDIS_CONNECTION', 'default'),
            // 键前缀
            'prefix' => 'queue:',
            // 队列名称
            'name' => 'default',
            // 任务处理超时时间（秒），大于 0 时消息会进入 reserved 集合用于超时检测
            'handle_timeout' => 60,
            // pop超时时间（秒）
            'timeout' => 1,
            // 消费间隔（秒）
            'timespan' => 3,
        ],
        'redisStream' => [
            'driver' => \Larmias\AsyncQueue\Driver\RedisStream::class,
            // redis name
            'redis_name' => env('QUEUE_REDIS_CONNECTION', 'default'),
            // 键前缀
            'prefix' => 'queue:',
            // 队列名称
            'name' => 'default',
            // 队列最大长度，0 表示不限制
            'maxlength' => 0,
            // 队列最大长度近似模式
            'approximate' => false,
            // pop超时时间（秒）
            'timeout' => 1,
            // 消费间隔（秒）
            'timespan' => 3,
        ]
    ]
];