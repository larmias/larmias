<?php

declare(strict_types=1);

use Larmias\Di\Providers\DiServiceProvider;
use Larmias\Dispatcher\Providers\DispatcherServiceProvider;
use Larmias\JsonRpc\Providers\JsonRpcServiceProvider;

return [
    // none 模式下不启动引擎 worker，应用初始化由 tests/bootstrap.php 的 initialize() 触发。
    // 这里列出测试所需的最小 provider 集合；initialize() 会通过 config('app.providers') 装载它们。
    'providers' => [
        DiServiceProvider::class,
        DispatcherServiceProvider::class,
        JsonRpcServiceProvider::class,
    ],
];
