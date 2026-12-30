<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Larmias\Contracts\Coroutine\CoroutineCallableInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Engine\Swoole\Coroutine\CoroutineCallable;
use Swoole\Coroutine as SwooleCoroutine;
use RuntimeException;
use ArrayObject;
use function max;
use function sprintf;

class Coroutine implements CoroutineInterface
{
    /**
     * 创建协程并执行
     * @param callable $callable
     * @param ...$params
     * @return CoroutineCallableInterface
     */
    public function create(callable $callable, ...$params): CoroutineCallableInterface
    {
        $coCallable = new CoroutineCallable();
        return $coCallable->execute($callable, ...$params);
    }

    /**
     * 获取协程id
     * @return int
     */
    public function id(): int
    {
        return SwooleCoroutine::getCid();
    }

    /**
     * 获取协程pid
     * @param int|null $id
     * @return int
     */
    public function pid(?int $id = null): int
    {
        if ($id) {
            $cid = SwooleCoroutine::getPcid($id);
            if ($cid === false) {
                throw new RuntimeException(sprintf('Coroutine #%d has been destroyed.', $id));
            }
        } else {
            $cid = SwooleCoroutine::getPcid();
            if ($cid === false) {
                throw new RuntimeException('Non-Coroutine environment don\'t has parent coroutine id.');
            }
        }
        return max(0, $cid);
    }

    /**
     * 设置协程配置
     * @param array $config
     * @return void
     */
    public function set(array $config): void
    {
        SwooleCoroutine::set($config);
    }

    /**
     * 协程结束执行
     * @param callable $callable
     * @return void
     */
    public function defer(callable $callable): void
    {
        SwooleCoroutine::defer($callable);
    }

    /**
     * 获取协程上下文对象
     * @param int|null $id
     * @return ArrayObject|null
     */
    public function getContextFor(?int $id = null): ?ArrayObject
    {
        return $id === null ? SwooleCoroutine::getContext() : SwooleCoroutine::getContext($id);
    }

    /**
     * 让出当前协程的执行权
     * @param mixed $value
     * @return mixed
     */
    public function yield(mixed $value = null): mixed
    {
        return SwooleCoroutine::yield();
    }

    /**
     * 恢复协程执行权
     * @param int $id
     * @param mixed ...$params
     * @return mixed
     */
    public function resume(int $id, mixed ...$params): mixed
    {
        return SwooleCoroutine::resume($id);
    }

    /**
     * 取消某个协程
     * @param int $id
     * @return bool
     */
    public function cancel(int $id): bool
    {
        return SwooleCoroutine::cancel($id);
    }

    public function isCoroutine(): bool
    {
        return $this->id() > 0;
    }

    public function isFiber(): bool
    {
        return false;
    }

    public function isTrueAsync(): bool
    {
        return $this->isCoroutine() && ! $this->isFiber();
    }
}