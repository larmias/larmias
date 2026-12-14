<?php

declare(strict_types=1);

use Larmias\Coroutine\Providers\CoroutineServiceProvider;
use Larmias\Di\Providers\DiServiceProvider;
use Larmias\Dispatcher\Providers\DispatcherServiceProvider;
use Larmias\Facade\Providers\FacadeServiceProvider;
use Larmias\JsonRpc\Providers\JsonRpcServiceProvider;
use Larmias\SharedMemory\Providers\SharedMemoryServiceProvider;

return [
    // none 模式下不启动引擎 worker，应用初始化由 tests/bootstrap.php 的 initialize() 触发。
    // 这里列出测试所需的最小 provider 集合；initialize() 会通过 config('app.providers') 装载它们。
    'providers' => [
        DiServiceProvider::class,
        FacadeServiceProvider::class,
        DispatcherServiceProvider::class,
        JsonRpcServiceProvider::class,
        // SharedMemory\Server 的构造依赖 CommandExecutorInterface 与 Sync\LockerInterface，
        // 缺少这两个 provider 时 tests/SharedMemory/server.php 无法启动。
        CoroutineServiceProvider::class,
        SharedMemoryServiceProvider::class,
    ],
];
