<?php

declare(strict_types=1);

use Larmias\Client\Providers\ClientServiceProvider;
use Larmias\Client\Runtime;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TaskExecutorInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\Engine\Constants;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Run;
use Larmias\Engine\Swoole\Driver;
use Larmias\Task\Providers\TaskServiceProvider;

/** @var ApplicationInterface $app */
$app = require __DIR__ . '/../app.php';

// 测试应用未走 discover，手动注册任务与客户端服务
$app->register(ClientServiceProvider::class);
$app->register(TaskServiceProvider::class);

$run = new Run($app->getContainer());

$run->set(['driver' => Driver::class, 'settings' => [
    Constants::OPTION_MODE => Constants::MODE_BASE,
    Constants::OPTION_ENABLE_COROUTINE => true,
    'swoole_max_wait_time' => 30,
]]);

$run(function (WorkerInterface $worker, KernelInterface $kernel) use ($app) {
    $container = $app->getContainer();
    // 异步客户端依赖独立的 Runtime 状态
    Runtime::setEventLoop($container->get(EventLoopInterface::class));
    Runtime::setTimer($container->get(TimerInterface::class));
    if ($container->has(CoroutineInterface::class)) {
        Runtime::setCoroutine($container->get(CoroutineInterface::class));
    }

    /** @var TaskExecutorInterface $executor */
    $executor = $container->get(TaskExecutorInterface::class);
    $executor->execute(function () {
        sleep(2);
        var_dump('异步任务1');
        return 1;
    });

    $executor->execute(function () {
        sleep(1);
        var_dump('异步任务2');
        return 2;
    });

    var_dump($executor->syncExecute(function () {
        sleep(3);
        var_dump('sync异步任务3');
        return ['id' => bin2hex(random_bytes(16))];
    }));
});
