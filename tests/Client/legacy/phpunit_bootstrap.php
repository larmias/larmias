<?php

declare(strict_types=1);

/** 供 swoole-cli 运行 Client 测试使用：补齐事件循环与定时器绑定 */

require __DIR__ . '/../app.php';

use Larmias\Client\Runtime;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Engine\Swoole\EventLoop;
use Larmias\Engine\Swoole\Timer;

$container = ApplicationContext::getContainer();
$container->bind(EventLoopInterface::class, EventLoop::class);
$container->bind(TimerInterface::class, Timer::class);

Runtime::setEventLoop($container->get(EventLoopInterface::class));
Runtime::setTimer($container->get(TimerInterface::class));
