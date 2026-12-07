<?php

$app = require __DIR__ . '/../app.php';

\Larmias\Framework\run(function () {
    $httpClient = new \Larmias\Client\HttpClient();
    $response = $httpClient->request('http://192.168.33.99:9901', [
        'path' => '/'
    ]);
    var_dump($response->getBody()->getContents());
}, [
    'driver' => Larmias\Engine\Swoole\Driver::class,
    'settings' => [
        'event_loop_class' => \Workerman\Events\Fiber::class,
    ]
]);