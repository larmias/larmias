<?php

declare(strict_types=1);

return [
    'enabled' => \Larmias\Support\env('APP_DEBUG', false),
    'output_default' => \Larmias\Support\env('TRACE_OUTPUT', 'socketLog'),
    'collectors' => [
        \Larmias\Trace\Contracts\TraceInterface::HTTP => \Larmias\Trace\Collectors\HttpCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::SQL => \Larmias\Trace\Collectors\SqlExecutedCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::LOG => \Larmias\Trace\Collectors\LogCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::CACHE => \Larmias\Trace\Collectors\CacheCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::REDIS => \Larmias\Trace\Collectors\RedisCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::EXCEPT => \Larmias\Trace\Collectors\ExceptCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::DEBUG => \Larmias\Trace\Collectors\DebugCollector::class,
    ],
    'output' => [
        'socketLog' => [
            'handler' => \Larmias\Trace\Output\SocketLog::class,
            'url' => 'http://localhost:1116',
            'force_client_ids' => [],
            'allow_client_ids' => [],
        ],
        'webSocketLog' => [
            'handler' => \Larmias\Trace\Output\WebSocketLog::class,
            'url' => \Larmias\Support\env('TRACE_WEBSOCKET_URL', 'http://localhost:8080'),
        ],
    ],
    'listener' => [
        \Larmias\Trace\Listeners\HttpRequestListener::class,
        \Larmias\Trace\Listeners\DatabaseQueryExecutedListener::class,
        \Larmias\Trace\Listeners\LogWriteListener::class,
        \Larmias\Trace\Listeners\CacheOperatorListener::class,
        \Larmias\Trace\Listeners\RedisCommandListener::class,
    ]
];