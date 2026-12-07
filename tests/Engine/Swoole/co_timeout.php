<?php

\Co\run(function () {
    echo 'task start...' . PHP_EOL;

    $running = true;
    $coId = \Swoole\Coroutine::getCid();
    \Swoole\Timer::after(3000, function () use (&$running, $coId) {
        echo 'task timeout...' . PHP_EOL;
        $running = false;
        \Swoole\Coroutine::cancel($coId);
    });

    while ($running) {
        sleep(10);
    }

    echo 'task end...' . PHP_EOL;
});