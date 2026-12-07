<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Larmias\Contracts\EventLoopInterface;
use Swoole\Coroutine;
use Swoole\Event;
use Throwable;
use const SWOOLE_EVENT_READ;
use const SWOOLE_EVENT_WRITE;

class EventLoop implements EventLoopInterface
{
    /**
     * 读事件表 fd => [callable, array]
     * @var array<int, array{0: callable, 1: array}>
     */
    protected array $readEvents = [];

    /**
     * 写事件表 fd => [callable, array]
     * @var array<int, array{0: callable, 1: array}>
     */
    protected array $writeEvents = [];

    /**
     * 错误处理器
     * @var callable|null
     */
    protected $errorHandler = null;

    /**
     * 是否正在/已经停止
     * @var bool
     */
    protected bool $stopping = false;

    /**
     * {@inheritdoc}
     */
    public function onReadable($stream, callable $func): bool
    {
        $fd = (int)$stream;
        if (!isset($this->readEvents[$fd]) && !isset($this->writeEvents[$fd])) {
            Event::add($stream, fn() => $this->callRead($fd), null, SWOOLE_EVENT_READ);
        } elseif (isset($this->writeEvents[$fd])) {
            Event::set($stream, fn() => $this->callRead($fd), null, SWOOLE_EVENT_READ | SWOOLE_EVENT_WRITE);
        } else {
            Event::set($stream, fn() => $this->callRead($fd), null, SWOOLE_EVENT_READ);
        }

        $this->readEvents[$fd] = [$func, [$stream]];
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function offReadable($stream): bool
    {
        $fd = (int)$stream;
        if (!isset($this->readEvents[$fd])) {
            return false;
        }
        unset($this->readEvents[$fd]);
        if (!isset($this->writeEvents[$fd])) {
            Event::del($stream);
            return true;
        }
        Event::set($stream, null, null, SWOOLE_EVENT_WRITE);
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function onWritable($stream, callable $func): bool
    {
        $fd = (int)$stream;
        if (!isset($this->readEvents[$fd]) && !isset($this->writeEvents[$fd])) {
            Event::add($stream, null, fn() => $this->callWrite($fd), SWOOLE_EVENT_WRITE);
        } elseif (isset($this->readEvents[$fd])) {
            Event::set($stream, null, fn() => $this->callWrite($fd), SWOOLE_EVENT_WRITE | SWOOLE_EVENT_READ);
        } else {
            Event::set($stream, null, fn() => $this->callWrite($fd), SWOOLE_EVENT_WRITE);
        }

        $this->writeEvents[$fd] = [$func, [$stream]];
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function offWritable($stream): bool
    {
        $fd = (int)$stream;
        if (!isset($this->writeEvents[$fd])) {
            return false;
        }
        unset($this->writeEvents[$fd]);
        if (!isset($this->readEvents[$fd])) {
            Event::del($stream);
            return true;
        }
        Event::set($stream, null, null, SWOOLE_EVENT_READ);
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function run(): void
    {
        Event::wait();
    }

    /**
     * {@inheritdoc}
     */
    public function stop(): void
    {
        if ($this->stopping) {
            return;
        }
        $this->stopping = true;

        // 先取消所有协程，再等待其退出，避免 Event::exit() 后协程仍持有资源
        foreach (Coroutine::listCoroutines() as $coroutine) {
            Coroutine::cancel($coroutine);
        }
        usleep(200000);
        Event::exit();
    }

    /**
     * 设置错误处理器。用户回调抛出的异常会交给它处理。
     * @param callable|null $errorHandler
     * @return void
     */
    public function setErrorHandler(?callable $errorHandler): void
    {
        $this->errorHandler = $errorHandler;
    }

    /**
     * 当前是否处于停止状态
     * @return bool
     */
    public function isStopping(): bool
    {
        return $this->stopping;
    }

    /**
     * 触发 fd 对应的读回调
     */
    protected function callRead(int $fd): void
    {
        if (isset($this->readEvents[$fd])) {
            [$func, $args] = $this->readEvents[$fd];
            $this->safeCall($func, $args);
        }
    }

    /**
     * 触发 fd 对应的写回调
     */
    protected function callWrite(int $fd): void
    {
        if (isset($this->writeEvents[$fd])) {
            [$func, $args] = $this->writeEvents[$fd];
            $this->safeCall($func, $args);
        }
    }

    /**
     * 在独立协程中安全地调用用户回调，异常交给错误处理器。
     */
    protected function safeCall(callable $func, array $args = []): void
    {
        Coroutine::create(function () use ($func, $args): void {
            try {
                $func(...$args);
            } catch (Throwable $e) {
                if ($this->errorHandler === null) {
                    echo $e;
                } else {
                    ($this->errorHandler)($e);
                }
            }
        });
    }
}
