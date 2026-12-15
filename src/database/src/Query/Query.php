<?php

declare(strict_types=1);

namespace Larmias\Database\Query;

use Larmias\Database\Exceptions\ResourceNotFoundException;
use Larmias\Database\Query\Contracts\QueryInterface;
use Larmias\Contracts\CollectionInterface;
use Larmias\Collection\Collection;
use Throwable;
use function sprintf;
use function Larmias\Collection\data_get;
use function Larmias\Support\throw_if;

class Query extends BaseQuery implements QueryInterface
{
    /**
     * 获取数据集合
     * @return CollectionInterface
     */
    public function get(): CollectionInterface
    {
        return Collection::make($this->buildQuery()->getResultSet());
    }

    /**
     * 获取第一条数据
     * @return array|null
     */
    public function first(): ?array
    {
        return $this->cloneQuery()->limit(1)->get()->first();
    }

    /**
     * 获取第一条数据 查询失败抛出异常
     * @return array
     * @throws ResourceNotFoundException|Throwable
     */
    public function firstOrFail(): array
    {
        $data = $this->first();

        throw_if(
            $data === null,
            ResourceNotFoundException::class,
            sprintf('table=%s', $this->getTable())
        );

        return $data;
    }

    /**
     * 根据主键查询数据
     * @param int|string $id
     * @return array|null
     */
    public function find(int|string $id): ?array
    {
        return $this->cloneQuery()->where($this->getPrimaryKey(), $id)->first();
    }

    /**
     * 根据主键查询数据 查询失败抛出异常
     * @param int|string $id
     * @return array
     * @throws ResourceNotFoundException|Throwable
     */
    public function findOrFail(int|string $id): array
    {
        $data = $this->find($id);

        throw_if(
            $data === null,
            ResourceNotFoundException::class,
            sprintf('table=%s, %s=%s not found', $this->getTable(), $this->getPrimaryKey(), $id)
        );

        return $data;
    }

    /**
     * 查询单列值
     * @param string $name
     * @param mixed|null $default
     * @return mixed
     */
    public function value(string $name, mixed $default = null): mixed
    {
        $query = $this->cloneQuery();
        $keys = $this->prepareQueryFields($query, [$name]);
        $data = $query->first();
        return $this->readResultValue($data, $keys[$name], $default);
    }

    /**
     * 查询单列值列表
     * @param string|null $value
     * @param string|null $key
     * @return CollectionInterface
     */
    public function pluck(?string $value, ?string $key = null): CollectionInterface
    {
        $query = $this->cloneQuery();
        $fields = [];
        if ($value !== null && $value !== '') {
            $fields[] = $value;
            if ($key !== null && $key !== '') {
                $fields[] = $key;
            }
        }
        $keys = $this->prepareQueryFields($query, $fields);
        $valueKey = $value !== null && $value !== '' ? ($keys[$value] ?? $value) : $value;
        $keyKey = $key !== null && $key !== '' ? ($keys[$key] ?? $key) : $key;

        return $query->get()->pluck($valueKey, $keyKey);
    }
}