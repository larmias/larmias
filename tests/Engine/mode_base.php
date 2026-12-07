<?php

use Larmias\Contracts\SignalHandlerInterface;
use Larmias\Coroutine\ChannelFactory;
use Larmias\Coroutine\Coroutine;
use Larmias\Engine\Constants;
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
        'mode' => Constants::MODE_BASE,
    ]
]);

$run(function (WorkerInterface $worker, KernelInterface $kernel) use ($driver, $driverClass, $container) {
    println('run in ' . $driverClass);
    $closeChan = ChannelFactory::make();
    /** @var SignalHandlerInterface $signalHandler */
    $signalHandler = $container->get(SignalHandlerInterface::class);
    $signalHandler->onSignal(SIGINT, function () use ($kernel, $closeChan) {
        $closeChan->close();
        $kernel->stop();
    });

    if ($driverClass === SwooleDriver::class) {
        Coroutine::create(function () use ($closeChan) {
            while (!$closeChan->isClosing()) {
                println('co...');
                sleep(1);
            }
        });
    }

    $timerId = Timer::tick(1000, function () {
        println('tick...');
    });

    Timer::after(3000, function () use ($timerId, $closeChan, $signalHandler) {
        Timer::del($timerId);
        $closeChan->close();
        $signalHandler->offSignal(SIGINT);
        println('after...');
    });

    println('hello,' . $driver);
});