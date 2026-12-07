<?php

$app = require __DIR__ . '/../app.php';

\Larmias\Framework\run(function () {

}, [
    'driver' => Larmias\Engine\Swoole\Driver::class,
]);