<?php

declare(strict_types=1);

namespace LarmiasTest;

use Larmias\Client\Runtime;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Engine\Swoole\EventLoop;
use Larmias\Engine\Swoole\Timer;
use Larmias\Testing\Engine;
use Larmias\Testing\TestCase as BaseTestCase;
use RuntimeException;
use Swoole\Coroutine;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    /**
     * 当前测试容器，由 tests/bootstrap.php 初始化.
     */
    protected function container(): ContainerInterface
    {
        if (! ApplicationContext::hasContainer()) {
            throw new RuntimeException('Test container is not initialized. Did you forget tests/bootstrap.php?');
        }
        return ApplicationContext::getContainer();
    }

    /**
     * 当前测试应用实例.
     */
    protected function app(): ApplicationInterface
    {
        $app = $this->container()->get(ApplicationInterface::class);
        if (! $app instanceof ApplicationInterface) {
            throw new RuntimeException('Test application is not initialized.');
        }
        return $app;
    }

    /**
     * 为客户端流式测试绑定 Swoole 事件循环.
     *
     * Larmias\Client\Runtime 与引擎的事件循环是两套独立状态，引擎启动不会自动
     * 填充 Runtime，因此 none 与 swoole 模式都必须显式绑定，异步客户端才有事件循环可用。
     */
    protected function bindSwooleEventLoop(): void
    {
        $this->requireExtension('swoole');
        if (Engine::name() === 'workerman') {
            $this->markTestSkipped('Stream tests require engine=none or engine=swoole.');
        }

        $container = $this->container();
        $container->bind(EventLoopInterface::class, EventLoop::class);
        $container->bind(TimerInterface::class, Timer::class);
        Runtime::setEventLoop($container->get(EventLoopInterface::class));
        Runtime::setTimer($container->get(TimerInterface::class));
        if ($container->has(CoroutineInterface::class)) {
            Runtime::setCoroutine($container->get(CoroutineInterface::class));
        }
    }

    /**
     * 在协程中执行；已在协程中则直接执行.
     */
    protected function runInCoroutine(callable $callback): mixed
    {
        if (Engine::name() === 'workerman') {
            return $this->runInWorkermanCoroutine($callback);
        }

        if (! extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required for coroutine tests.');
        }

        if (Coroutine::getCid() > 0) {
            return $callback();
        }

        $result = null;
        \Swoole\Coroutine\run(function () use (&$result, $callback): void {
            try {
                $result = $callback();
            } catch (Throwable $e) {
                $result = $e;
            }
        });

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }

    /**
     * Workerman Fiber 协程：创建协程后驱动事件循环直到结束
     */
    private function runInWorkermanCoroutine(callable $callback): mixed
    {
        if (! class_exists(\Workerman\Coroutine::class)) {
            $this->markTestSkipped('Workerman coroutine is not available.');
        }

        $eventLoop = $this->container()->get(EventLoopInterface::class);
        $result = null;
        \Workerman\Coroutine::create(function () use (&$result, $callback, $eventLoop): void {
            try {
                $result = $callback();
            } catch (Throwable $e) {
                $result = $e;
            } finally {
                $eventLoop->stop();
            }
        });
        $eventLoop->run();

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }
}
