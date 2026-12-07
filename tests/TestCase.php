<?php

declare(strict_types=1);

namespace LarmiasTest;

use Larmias\Client\Runtime;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Engine\Swoole\EventLoop;
use Larmias\Engine\Swoole\Timer;
use Larmias\Testing\Engine;
use PHPUnit\Framework\TestCase as BaseTestCase;
use RuntimeException;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    /**
     * 当前测试容器，由 tests/bootstrap.php 初始化
     */
    protected function container(): ContainerInterface
    {
        if (!ApplicationContext::hasContainer()) {
            throw new RuntimeException('Test container is not initialized. Did you forget tests/bootstrap.php?');
        }
        return ApplicationContext::getContainer();
    }

    /**
     * 当前测试应用实例
     */
    protected function app(): ApplicationInterface
    {
        $app = $this->container()->get(ApplicationInterface::class);
        if (!$app instanceof ApplicationInterface) {
            throw new RuntimeException('Test application is not initialized.');
        }
        return $app;
    }

    /**
     * 要求当前测试运行在指定引擎下，否则跳过
     */
    protected function requireEngine(string $engine): void
    {
        $current = Engine::name();
        if ($current !== $engine) {
            $this->markTestSkipped(sprintf('This test requires engine "%s", current is "%s".', $engine, $current ?? 'unknown'));
        }
    }

    /**
     * 要求当前测试运行在引擎进程中，否则跳过
     */
    protected function requireEngineProcess(): void
    {
        $current = Engine::name();
        if ($current === null || $current === 'none') {
            $this->markTestSkipped('This test requires an engine process (use --engine=swoole|workerman).');
        }
    }

    /**
     * 要求加载指定扩展，否则跳过
     */
    protected function requireExtension(string $extension): void
    {
        if (!extension_loaded($extension)) {
            $this->markTestSkipped(sprintf('Extension "%s" is required.', $extension));
        }
    }

    /**
     * 为客户端流式测试绑定 Swoole 事件循环；引擎进程下已自动绑定则跳过
     */
    protected function bindSwooleEventLoop(): void
    {
        $this->requireExtension('swoole');
        if (Engine::name() === 'workerman') {
            $this->markTestSkipped('Stream tests require engine=none or engine=swoole.');
        }
        if (Engine::name() === 'swoole') {
            return;
        }

        $container = $this->container();
        $container->bind(EventLoopInterface::class, EventLoop::class);
        $container->bind(TimerInterface::class, Timer::class);
        Runtime::setEventLoop($container->get(EventLoopInterface::class));
        Runtime::setTimer($container->get(TimerInterface::class));
    }

    /**
     * 在协程中执行；已在协程中则直接执行
     */
    protected function runInCoroutine(callable $callback): mixed
    {
        if (Engine::name() === 'workerman') {
            return $this->runInWorkermanCoroutine($callback);
        }

        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required for coroutine tests.');
        }

        if (\Swoole\Coroutine::getCid() > 0) {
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
        if (!class_exists(\Workerman\Coroutine::class)) {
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
