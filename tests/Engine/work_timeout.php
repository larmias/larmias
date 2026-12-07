<?php

use Larmias\Contracts\SignalHandlerInterface;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Contracts\WorkerInterface;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Run;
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
    'settings' => [],
]);


$run(function (WorkerInterface $worker, KernelInterface $kernel) use ($driver, $driverClass, $container) {
    println('run in ' . $driverClass);
    $running = true;
    /** @var SignalHandlerInterface $signalHandler */
    $signalHandler = $container->get(SignalHandlerInterface::class);
    $signalHandler->onSignal(SIGALRM, function () use (&$running, $signalHandler) {
        $running = false;
        println('Alarm signal triggered.');
    });

    $signalHandler->alarm(3);

    while ($running) {
        println('working...');
        sleep(1);
    }
});