<?php

declare(strict_types=1);

namespace Larmias\Database\Model;

use Closure;
use InvalidArgumentException;
use Larmias\Collection\Arr;
use Larmias\Database\Exceptions\ResourceNotFoundException;
use Larmias\Database\Model;
use Larmias\Database\Model\Concerns\ModelRelationQuery;
use Larmias\Database\Model\Contracts\CollectionInterface;
use Larmias\Database\Model\Contracts\QueryInterface;
use Larmias\Database\Model\Contracts\ScopeInterface;
use Larmias\Database\Query\BaseQuery;
use Larmias\Stringable\Str;
use Throwable;

use function array_filter;
use function array_map;
use function Larmias\Support\throw_if;
use function sprintf;
use function str_contains;

class Query extends BaseQuery implements QueryInterface
{
    use ModelRelationQuery;

    /**
     * Query __call.
     * @param array<mixed> $args
     * @return mixed
     */
    public function __call(string $method, array $args)
    {
        if (method_exists($this->model, 'scope' . $method)) {
            // 动态调用命名范围
            $method = 'scope' . $method;
            array_unshift($args, $this);
            call_user_func_array([$this->model, $method], $args);
            return $this;
        }

        return parent::__call($method, $args);
    }

    /**
     * 插入数据.
     * @param null|array<mixed> $data
     */
    public function insert(?array $data = null): int
    {
        $this->setData($data);

        return parent::insert();
    }

    /**
     * 插入数据返回新增ID.
     * @param null|array<mixed> $data
     */
    public function insertGetId(?array $data = null): ?string
    {
        $this->setData($data);

        return parent::insertGetId();
    }

    /**
     * 批量插入数据.
     * @param null|array<mixed> $data
     */
    public function insertAll(?array $data = null): int
    {
        $this->setData($data);

        return parent::insertAll();
    }

    /**
     * 更新数据.
     * @param null|array<mixed> $data
     */
    public function update(?array $data = null, mixed $condition = null): int
    {
        $this->setData($data, true);

        $query = $this->cloneQuery();
        $query->where($this->model->getWhere());

        $result = $query->buildExecute('update', null, $condition)->getRowCount();

        $this->resetWriteState();

        return $result;
    }

    /**
     * 删除数据.
     */
    public function delete(mixed $condition = null): int
    {
        $query = $this->cloneQuery();
        $query->where($this->model->getWhere());

        return $query->buildExecute('delete', condition: $condition)->getRowCount();
    }

    /**
     * 获取数据集合.
     */
    public function get(): CollectionInterface
    {
        return $this->toModelCollection($this->buildQuery()->getResultSet());
    }

    /**
     * 获取第一条数据.
     */
    public function first(): ?Model
    {
        /* @var Model|null */
        return $this->cloneQuery()->limit(1)->get()->first();
    }

    /**
     * 获取第一条数据 查询失败抛出异常.
     * @throws ResourceNotFoundException|Throwable
     */
    public function firstOrFail(): Model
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
     */
    public function find(int|string $id): ?Model
    {
        return $this->cloneQuery()->where($this->getPrimaryKey(), $id)->first();
    }

    /**
     * 根据主键查询数据 查询失败抛出异常.
     * @throws ResourceNotFoundException|Throwable
     */
    public function findOrFail(int|string $id): Model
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

    /**
     * 设置查询作用域
     * @param array<mixed>|Closure|string $scope
     * @param mixed ...$args
     */
    public function scope(array|Closure|string $scope, ...$args): static
    {
        array_unshift($args, $this);

        if ($scope instanceof Closure) {
            call_user_func_array($scope, $args);
            return $this;
        }

        if (is_string($scope)) {
            $scope = explode(',', $scope);
        }

        foreach ($scope as $name) {
            $name = trim($name);

            if (str_contains($name, '\\')) {
                /** @var ScopeInterface $scopeInstance */
                $scopeInstance = new $name();
                $scopeInstance->apply(...$args);
                continue;
            }

            $method = 'scope' . Str::studly($name);

            if (! method_exists($this->model, $method)) {
                throw new InvalidArgumentException('scope not exists: ' . $name);
            }

            call_user_func_array([$this->model, $method], $args);
        }
        return $this;
    }

    /**
     * 设置写入数据.
     * @param null|array<mixed> $data
     */
    protected function setData(?array $data = null, bool $isUpdate = false): void
    {
        if ($data) {
            $this->data($data);
        }

        $data = $this->getData();
        $isTwoDimension = $this->isTwoDimension($data);

        $this->data(
            $isTwoDimension
                ? array_map(fn ($item) => $this->handleData($item, $isUpdate), $data)
                : $this->handleData($data, $isUpdate)
        );
    }

    /**
     * @param array<mixed> $data
     */
    protected function isTwoDimension(array $data): bool
    {
        return Arr::isList($data) && Arr::isTwoDimension($data);
    }

    /**
     * 处理写入数据.
     * @param array<mixed> $data
     * @return array<mixed>
     */
    protected function handleData(array $data, bool $isUpdate = false): array
    {
        $data = array_filter($data, fn ($key) => $this->model->isFillable($key), ARRAY_FILTER_USE_KEY);

        $this->model->checkDataWrite($data, $isUpdate);

        return $data;
    }

    protected function newCollection(mixed $items = []): CollectionInterface
    {
        return new Collection($items);
    }
}
