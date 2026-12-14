<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Coroutine;

use Swoole\Coroutine;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\WaitGroup;
use Throwable;

use function call_user_func;
use function Larmias\Support\format_exception;
use function Larmias\Support\println;

class Waiter
{
    protected WaitGroup $waitGroup;

    /**
     * 是否已进入关闭阶段
     * @var bool
     */
    protected bool $closed = false;

    /**
     * 任务异常处理器，未设置时直接打印
     * @var callable|null
     */
    protected mixed $errorHandler = null;

    public function __construct(protected int $timeout = 0)
    {
        $this->waitGroup = new WaitGroup();
    }

    /**
     * 并发执行任务，并纳入关闭等待
     * @param callable $callback
     * @return self
     */
    public function add(callable $callback): self
    {
        if ($this->closed) {
            $this->invoke($callback);
            return $this;
        }

        $this->waitGroup->add();
        Coroutine::create(function () use ($callback) {
            try {
                $this->invoke($callback);
            } finally {
                $this->waitGroup->count() > 0 && $this->waitGroup->done();
            }
        });
        return $this;
    }

    /**
     * 在调用方协程内执行任务，并纳入关闭等待（不额外创建协程）
     */
    public function track(callable $callback): self
    {
        if ($this->closed) {
            $this->invoke($callback);
            return $this;
        }

        $this->waitGroup->add();
        try {
            $this->invoke($callback);
        } finally {
            $this->waitGroup->count() > 0 && $this->waitGroup->done();
        }
        return $this;
    }

    public function done(): void
    {
        $this->closed = true;
    }

    /**
     * @param callable|null $errorHandler
     * @return self
     */
    public function setErrorHandler(?callable $errorHandler): self
    {
        $this->errorHandler = $errorHandler;
        return $this;
    }

    /**
     * 等待关闭阶段的任务排空，超时后直接返回。
     * 使用 WaitGroup 原生超时，避免额外定时器在进程退出时残留。
     */
    public function wait(?callable $callback = null): void
    {
        $callback && call_user_func($callback);

        $this->waitGroup->wait($this->timeout > 0 ? (float) $this->timeout : -1);
    }

    /**
     * @param callable $callback
     * @return void
     */
    protected function invoke(callable $callback): void
    {
        try {
            call_user_func($callback);
        } catch (CanceledException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->handleError($e);
        }
    }

    protected function handleError(Throwable $e): void
    {
        if ($this->errorHandler !== null) {
            ($this->errorHandler)($e);
            return;
        }

        println(format_exception($e));
    }
}
