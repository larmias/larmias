<?php

use Larmias\Client\Http\SseEvent;

$app = require __DIR__ . '/../app.php';

\Larmias\Framework\run(function () {
    $httpClient = new \Larmias\Client\HttpClient();
    $httpClient->request('http://192.168.33.99:9901/sse', [
        'stream' => function (SseEvent $event) {
            dump($event);
        }
    ]);
}, [
    'driver' => Larmias\Engine\WorkerMan\Driver::class,
    'settings' => [
        'event_loop_class' => \Workerman\Events\Fiber::class,
    ]
]);