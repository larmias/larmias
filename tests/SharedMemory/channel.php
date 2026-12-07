<?php

use Larmias\Contracts\ApplicationInterface;

/** @var ApplicationInterface $app */
$app = require __DIR__ . '/../app.php';

\Larmias\Framework\run(function () {
    $channel = new Larmias\SharedMemory\Client\Channel(['password' => '123456']);
    $channel->subscribe(['chat', 'public'], function ($data) {
        var_dump($data);
    });
    $channel->publish('chat', 'hello chat');
    $channel->publish('public', 'hello public');
    $channel->channels(function ($data) {
        var_dump($data);
    });
}, [
    'driver' => Larmias\Engine\WorkerMan\Driver::class,
    'settings' => [
        'event_loop_class' => \Workerman\Events\Select::class,
    ]
]);