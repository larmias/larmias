<?php

declare(strict_types=1);

namespace Larmias\Database\Query;

use Larmias\Collection\Collection;
use Larmias\Contracts\CollectionInterface;
use Larmias\Database\Exceptions\ResourceNotFoundException;
use Larmias\Database\Query\Contracts\QueryInterface;
use Throwable;

use function Larmias\Support\throw_if;
use function sprintf;

class Query extends BaseQuery implements QueryInterface
{
    /**
     * 获取数据集合.
     */
    public function get(): CollectionInterface
    {
        return Collection::make($this->buildQuery()->getResultSet());
    }

    /**
     * 获取第一条数据.
     * @return null|array<mixed>
     */
    public function first(): ?array
    {
        return $this->cloneQuery()->limit(1)->get()->first();
    }

    /**
     * 获取第一条数据 查询失败抛出异常.
     * @return array<mixed>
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
     * 根据主键查询数据.
     * @return null|array<mixed>
     */
    public function find(int|string $id): ?array
    {
        return $this->cloneQuery()->where($this->getPrimaryKey(), $id)->first();
    }

    /**
     * 根据主键查询数据 查询失败抛出异常.
     * @return array<mixed>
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
     */
    public function value(string $name, mixed $default = null): mixed
    {
        $query = $this->cloneQuery();
        $keys = $this->prepareQueryFields($query, [$name]);
        $data = $query->first();
        return $this->readResultValue($data, $keys[$name], $default);
    }

    /**
     * 查询单列值列表.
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
