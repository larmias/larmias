<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Concerns;

use Closure;
use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CollectionInterface;
use Larmias\Database\Model\Pivot;
use Larmias\Database\Model\Relations\Relation;
use Larmias\Stringable\Str;
use RuntimeException;

use function array_key_exists;
use function array_merge;
use function explode;
use function in_array;
use function is_string;
use function str_contains;

/**
 * 模型常用便捷方法.
 *
 * @mixin Model
 */
trait ModelHelpers
{
    /**
     * 最近一次保存产生的变更.
     * @var array<mixed>
     */
    protected array $changes = [];

    /**
     * 是否是本次插入创建.
     */
    protected bool $wasRecentlyCreated = false;

    /**
     * 已解析的表名缓存.
     */
    protected ?string $resolvedTable = null;

    /**
     * 按条件查询，不存在则创建.
     * @param array<mixed> $attributes
     * @param array<mixed> $values
     */
    public static function firstOrCreate(array $attributes = [], array $values = []): static
    {
        /** @var null|static $instance */
        $instance = static::query()->where($attributes)->first();

        if ($instance === null) {
            /** @var static $created */
            $created = static::make()->setAttributes(array_merge($attributes, $values));
            $created->save();
            $instance = $created;
        }

        return $instance;
    }

    /**
     * 按条件查询，不存在则返回未保存实例.
     * @param array<mixed> $attributes
     * @param array<mixed> $values
     */
    public static function firstOrNew(array $attributes = [], array $values = []): static
    {
        /** @var null|static $instance */
        $instance = static::query()->where($attributes)->first();

        if ($instance !== null) {
            return $instance;
        }

        /** @var static $instance */
        $instance = static::make()->setAttributes(array_merge($attributes, $values));

        return $instance;
    }

    /**
     * 按条件更新，不存在则创建.
     * @param array<mixed> $attributes
     * @param array<mixed> $values
     */
    public static function updateOrCreate(array $attributes, array $values = []): static
    {
        /** @var null|static $instance */
        $instance = static::query()->where($attributes)->first();

        if ($instance === null) {
            /** @var static $instance */
            $instance = static::make()->setAttributes(array_merge($attributes, $values));
        } else {
            $instance->setAttributes($values);
        }

        $instance->save();

        return $instance;
    }

    /**
     * 重新从数据库加载当前模型.
     */
    public function refresh(): static
    {
        $key = $this->getPrimaryKey();
        $value = $this->getPrimaryValue();

        if ($value === null) {
            throw new RuntimeException('refresh() requires a model with primary key value');
        }

        $fresh = $this->newQuery()->where($key, $value)->first();

        if ($fresh === null) {
            throw new RuntimeException('model not found: ' . $key . '=' . $value);
        }

        $this->data($fresh->getData());
        $this->get = [];
        $this->relations = $fresh->getRelations();

        return $this;
    }

    /**
     * 获取数据库中的最新实例.
     */
    public function fresh(): ?static
    {
        $value = $this->getPrimaryValue();

        if ($value === null) {
            return null;
        }

        $model = $this->newQuery()->where($this->getPrimaryKey(), $value)->first();

        return $model instanceof static ? $model : null;
    }

    /**
     * 保存并同步关联.
     */
    public function push(): bool
    {
        if (! $this->save()) {
            return false;
        }

        foreach ($this->getRelations() as $relation) {
            if ($relation instanceof Pivot) {
                continue;
            }

            if ($relation instanceof Model) {
                if (! $relation->push()) {
                    return false;
                }
                continue;
            }

            if ($relation instanceof CollectionInterface) {
                foreach ($relation as $model) {
                    if ($model instanceof Model && ! $model->push()) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * 当前模型是否已持久化（不查库）.
     */
    public function exists(): bool
    {
        return $this->isExists();
    }

    /**
     * 当前是否已创建.
     */
    public function wasRecentlyCreated(): bool
    {
        return $this->wasRecentlyCreated;
    }

    /**
     * 未保存的变更数据.
     * @return array<mixed>
     */
    public function getDirty(): array
    {
        return $this->getChangedData();
    }

    /**
     * 最近一次保存的变更数据.
     * @return array<mixed>
     */
    public function getChanges(): array
    {
        return $this->changes;
    }

    /**
     * 是否有未保存的变更.
     * @param null|array<mixed> $attributes
     */
    public function isDirty(?array $attributes = null): bool
    {
        return $this->checkKeys($this->getDirty(), $attributes);
    }

    /**
     * 是否没有未保存的变更.
     * @param null|array<mixed> $attributes
     */
    public function isClean(?array $attributes = null): bool
    {
        return ! $this->isDirty($attributes);
    }

    /**
     * 最近一次保存是否修改了指定字段.
     * @param null|array<mixed> $attributes
     */
    public function wasChanged(?array $attributes = null): bool
    {
        return $this->checkKeys($this->changes, $attributes);
    }

    /**
     * 自增字段.
     * @param array<mixed> $extra
     */
    public function increment(string $column, float|int $amount = 1, array $extra = []): int
    {
        $result = $this->newQuery()->incr($column, (float) $amount)->update($extra ?: null);

        if ($result > 0) {
            $this->setDataValue($column, ($this->getDataValue($column) ?? 0) + $amount);

            foreach ($extra as $key => $value) {
                $this->setDataValue($key, $value);
            }

            $written = array_intersect_key($this->getData(), [$column => true] + $extra);
            $this->refreshOrigin($written);
        }

        return $result;
    }

    /**
     * 自减字段.
     * @param array<mixed> $extra
     */
    public function decrement(string $column, float|int $amount = 1, array $extra = []): int
    {
        $result = $this->newQuery()->decr($column, (float) $amount)->update($extra ?: null);

        if ($result > 0) {
            $this->setDataValue($column, ($this->getDataValue($column) ?? 0) - $amount);

            foreach ($extra as $key => $value) {
                $this->setDataValue($key, $value);
            }

            $written = array_intersect_key($this->getData(), [$column => true] + $extra);
            $this->refreshOrigin($written);
        }

        return $result;
    }

    /**
     * 统计关联数量并写入属性.
     * @param array<mixed>|string $relations
     */
    public function loadCount(array|string $relations): static
    {
        if (is_string($relations)) {
            $relations = explode(',', $relations);
        }

        foreach ($relations as $key => $value) {
            $path = is_string($key) ? $key : $value;
            $alias = is_string($key) ? $value : Str::snake($path) . '_count';
            $count = 0;

            if ($this->getPrimaryValue() !== null && ! str_contains($path, '.')) {
                $relation = $this->{$path}();

                if ($relation instanceof Relation) {
                    $count = $relation->query()->count();
                }
            }

            $this->setAttribute($alias, $count);
        }

        return $this;
    }

    /**
     * 不触发事件保存.
     * @param array<mixed> $data
     */
    public function saveQuietly(array $data = []): bool
    {
        return $this->withoutEvents(fn () => $this->save($data));
    }

    /**
     * 在无事件模式下执行.
     */
    public function withoutEvents(Closure $callback): mixed
    {
        $previous = $this->withEvent;
        $this->withEvent = false;

        try {
            return $callback();
        } finally {
            $this->withEvent = $previous;
        }
    }

    /**
     * 获取表名.
     */
    public function getTable(): string
    {
        if ($this->table !== null) {
            return $this->table;
        }

        return $this->resolvedTable ??= (string) $this->newQuery()->getTable();
    }

    /**
     * @param array<mixed> $data
     * @param null|array<mixed> $attributes
     */
    protected function checkKeys(array $data, ?array $attributes = null): bool
    {
        if ($attributes === null) {
            return ! empty($data);
        }

        foreach ($attributes as $key) {
            if (array_key_exists($key, $data)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $attributes
     * @return array<mixed>
     */
    protected function flattenAttributes(array $attributes): array
    {
        $result = [];

        foreach ($attributes as $attribute) {
            foreach ((array) $attribute as $item) {
                if (! in_array($item, $result, true)) {
                    $result[] = $item;
                }
            }
        }

        return $result;
    }
}
