<?php

declare(strict_types=1);

use Larmias\Coroutine\Coroutine;
use Larmias\Engine\Timer;
use Larmias\Engine\WorkerMan\Driver;
use Workerman\Events\Fiber;

$app = require __DIR__ . '/../app.php';

\Larmias\Framework\run(function () {
    echo date('Y-m-d H:i:s') . PHP_EOL;
    $value = '';
    $coId = Coroutine::id();
    Coroutine::create(function () use (&$value, $coId) {
        Timer::sleep(1);
        $value = date('Y-m-d H:i:s') . PHP_EOL;
        Coroutine::resume($coId);
    });
    Coroutine::yield();
    echo $value . PHP_EOL;
}, [
    'driver' => Driver::class,
    'settings' => [
        'event_loop_class' => Fiber::class,
    ],
]);
