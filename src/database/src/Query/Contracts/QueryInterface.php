<?php

declare(strict_types=1);

namespace Larmias\Database\Query\Contracts;

use Larmias\Contracts\CollectionInterface;
use Larmias\Database\Contracts\QueryInterface as BaseQueryInterface;
use Larmias\Database\Exceptions\ResourceNotFoundException;

interface QueryInterface extends BaseQueryInterface
{
    /**
     * 查询数据集合.
     */
    public function get(): CollectionInterface;

    /**
     * 获取第一条数据.
     * @return null|array<mixed>
     */
    public function first(): ?array;

    /**
     * 获取第一条数据失败抛出异常.
     * @return array<mixed>
     * @throws ResourceNotFoundException
     */
    public function firstOrFail(): array;

    /**
     * 根据主键查询数据.
     * @return null|array<mixed>
     */
    public function find(int|string $id): ?array;

    /**
     * 根据主键查询数据 失败抛出异常.
     * @return array<mixed>
     * @throws ResourceNotFoundException
     */
    public function findOrFail(int|string $id): array;

    /**
     * 获取单列值
     */
    public function value(string $name, mixed $default = null): mixed;

    /**
     * 获取单列值集合.
     */
    public function pluck(?string $value, ?string $key = null): CollectionInterface;
}
