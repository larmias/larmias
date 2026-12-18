<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Contracts;

use Closure;
use Larmias\Database\Contracts\QueryInterface as BaseQueryInterface;
use Larmias\Database\Exceptions\ResourceNotFoundException;
use Larmias\Database\Model;

interface QueryInterface extends BaseQueryInterface
{
    /**
     * 设置查询作用域
     * @param array<mixed>|Closure|string $scope
     * @param mixed ...$args
     */
    public function scope(array|Closure|string $scope, ...$args): static;

    /**
     * 设置查询模型.
     */
    public function setModel(Model $model): static;

    public function getModel(): Model;

    /**
     * 查询数据集合.
     */
    public function get(): CollectionInterface;

    /**
     * 获取第一条数据.
     */
    public function first(): ?Model;

    /**
     * 获取第一条数据失败抛出异常.
     * @throws ResourceNotFoundException
     */
    public function firstOrFail(): Model;

    /**
     * 根据主键查询数据.
     */
    public function find(int|string $id): ?Model;

    /**
     * 根据主键查询数据 失败抛出异常.
     * @throws ResourceNotFoundException
     */
    public function findOrFail(int|string $id): Model;

    /**
     * 获取单列值
     */
    public function value(string $name, mixed $default = null): mixed;

    /**
     * 获取单列值集合.
     */
    public function pluck(?string $value, ?string $key = null): CollectionInterface;
}
