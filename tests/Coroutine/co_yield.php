<?php

use Larmias\Coroutine\Coroutine;

$app = require __DIR__ . '/../app.php';

\Larmias\Framework\run(function () {
    echo date('Y-m-d H:i:s') . PHP_EOL;
    $value = '';
    $coId = Coroutine::id();
    Coroutine::create(function () use (&$value, $coId) {
        \Larmias\Engine\Timer::sleep(1);
        $value = date('Y-m-d H:i:s') . PHP_EOL;
        Coroutine::resume($coId);
    });
    Coroutine::yield();
    echo $value . PHP_EOL;
}, [
    'driver' => Larmias\Engine\WorkerMan\Driver::class,
    'settings' => [
        'event_loop_class' => \Workerman\Events\Fiber::class,
    ]
]);