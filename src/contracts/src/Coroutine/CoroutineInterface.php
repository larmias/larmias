<?php

declare(strict_types=1);

namespace Larmias\Contracts\Coroutine;

interface CoroutineInterface
{
    /**
     * 创建协程并执行
     * @param callable $callable
     * @param ...$params
     * @return CoroutineCallableInterface
     */
    public function create(callable $callable, ...$params): CoroutineCallableInterface;

    /**
     * 获取协程id
     * @return int
     */
    public function id(): int;

    /**
     * 获取协程pid
     * @param int|null $id
     * @return int
     */
    public function pid(?int $id = null): int;

    /**
     * 设置协程配置
     * @param array $config
     * @return void
     */
    public function set(array $config): void;

    /**
     * 协程结束执行
     * @param callable $callable
     * @return void
     */
    public function defer(callable $callable): void;

    /**
     * 让出当前协程的执行权
     * @param mixed $value
     * @return mixed
     */
    public function yield(mixed $value = null): mixed;

    /**
     * 恢复协程执行权
     * @param int $id
     * @param mixed ...$params
     * @return mixed
     */
    public function resume(int $id, mixed ...$params): mixed;

    /**
     * @return bool
     */
    public function isCoroutine(): bool;

    /**
     * @return bool
     */
    public function isFiber(): bool;

    /**
     * 是否处于引擎原生协程（非 Fiber 模拟的协程）
     * @return bool
     */
    public function isTrueAsync(): bool;
}