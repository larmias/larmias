<?php

use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Contracts\WorkerInterface;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Run;
use Larmias\Engine\Timer;
use function Larmias\Support\println;
use Larmias\Engine\Swoole\Driver as SwooleDriver;
use Larmias\Engine\WorkerMan\Driver as WorkerManDriver;

$driver = $argv[1] ?? 'swoole';
$driverClass = $driver == 'swoole' ? SwooleDriver::class : WorkerManDriver::class;
/** @var ApplicationInterface $app */
$app = require __DIR__ . '/../app.php';
$container = $app->getContainer();
$run = new Run($container);
$run->set([
    'driver' => $driverClass,
    'settings' => [
        'event_loop_class' => \Workerman\Events\Fiber::class,
    ]
]);

$run(function (WorkerInterface $worker, KernelInterface $kernel) use ($driver, $driverClass, $container) {
    println('run in ' . $driverClass);
    $timerId = Timer::tick(1000, function () {
        println('tick...');
    });

    Timer::after(3000, function () use ($timerId, $kernel) {
        Timer::del($timerId);
        println('after...');
        $kernel->stop();
    });

    println('hello,' . $driver);
});