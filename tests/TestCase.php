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
use Swoole\Coroutine\Channel;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    /**
     * 协程测试的默认超时（秒），避免用例卡死时把整个套件拖住
     */
    protected float $coroutineTimeout = 30.0;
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
     * 带超时兜底：回调卡住时抛出明确异常，而不是让整个套件挂死。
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
            $result = $this->runWithTimeout($callback);
        } else {
            $result = null;
            \Swoole\Coroutine\run(function () use (&$result, $callback): void {
                $result = $this->runWithTimeout($callback);
            });
        }

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }

    /**
     * 子协程执行并限时等待；结束后清理用例内泄漏的协程，超时则取消并抛出明确异常
     */
    private function runWithTimeout(callable $callback): mixed
    {
        $before = iterator_to_array(Coroutine::list(), false);
        $channel = new Channel(1);
        $result = null;
        $cid = Coroutine::create(function () use ($callback, $channel, &$result): void {
            try {
                $result = $callback();
            } catch (Throwable $e) {
                $result = $e;
            } finally {
                $channel->push(true);
            }
        });

        $finished = $channel->pop($this->coroutineTimeout) !== false;
        // 用例可能自己 create 了后台协程（例如慢请求、心跳），不清理会把事件循环占死
        $this->cancelLeakedCoroutines($before, $cid);

        if (! $finished) {
            return new RuntimeException(sprintf(
                'Coroutine test timed out after %.1fs. The callback or a coroutine it spawned is blocked.',
                $this->coroutineTimeout
            ));
        }

        return $result;
    }

    /**
     * 取消用例期间新建且未结束的协程
     * @param int[] $before
     * @param int $self
     */
    private function cancelLeakedCoroutines(array $before, int $self): void
    {
        $current = iterator_to_array(Coroutine::list(), false);
        foreach ($current as $cid) {
            if ($cid === $self || in_array($cid, $before, true) || ! Coroutine::exists($cid)) {
                continue;
            }
            Coroutine::cancel($cid);
        }
    }

    /**
     * Workerman Fiber 协程：创建协程后驱动事件循环直到结束，超时则退出并报错
     */
    private function runInWorkermanCoroutine(callable $callback): mixed
    {
        if (! class_exists(\Workerman\Coroutine::class)) {
            $this->markTestSkipped('Workerman coroutine is not available.');
        }

        $eventLoop = $this->container()->get(EventLoopInterface::class);
        $result = null;
        $finished = false;
        \Workerman\Coroutine::create(function () use (&$result, &$finished, $callback, $eventLoop): void {
            try {
                $result = $callback();
            } catch (Throwable $e) {
                $result = $e;
            } finally {
                $finished = true;
                $eventLoop->stop();
            }
        });

        // 非 Fiber 事件循环下 Coroutine::create 可能同步执行完毕，
        // 此时再进入 run() 会因 stop() 早于 run() 而永久阻塞
        if (! $finished) {
            \Workerman\Timer::add($this->coroutineTimeout, static function () use ($eventLoop): void {
                $eventLoop->stop();
            }, [], false);
            $eventLoop->run();
        }

        if (! $finished) {
            return new RuntimeException(sprintf(
                'Coroutine test timed out after %.1fs. The callback or a coroutine it spawned is blocked.',
                $this->coroutineTimeout
            ));
        }

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }
}
