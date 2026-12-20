<?php

declare(strict_types=1);

namespace Larmias\Framework\Support;

use Larmias\Context\ArrayContext;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ContextInterface;

class ApplicationInitializer
{
    /**
     * 确保应用已完成初始化；非引擎环境下缺少 Context 时绑定轻量兜底实现。
     */
    public static function ensure(ApplicationInterface $app): void
    {
        if ($app->isInitialize()) {
            return;
        }

        $container = $app->getContainer();
        if (! $container->has(ContextInterface::class) && ! $container->exists(ContextInterface::class)) {
            $container->bind(ContextInterface::class, new ArrayContext());
        }

        $app->initialize();
    }
}
