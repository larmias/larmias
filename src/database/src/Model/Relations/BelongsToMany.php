<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Larmias\Collection\Arr;
use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CollectionInterface;
use Larmias\Database\Model\Contracts\QueryInterface;
use Larmias\Database\Model\Pivot;
use RuntimeException;

use function array_diff;
use function array_intersect;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function sprintf;

class BelongsToMany extends Relation
{
    /**
     * 需要额外读取的中间表字段.
     * @var array<mixed>
     */
    protected array $pivotColumns = [];

    /**
     * 中间表查询条件.
     * @var array<mixed>
     */
    protected array $pivotWheres = [];

    /**
     * 中间表关联名（as() 自定义）.
     */
    protected ?string $pivotRelation = null;

    /**
     * 中间表 SQL 别名（每个关联实例唯一，避免嵌套遮蔽）.
     */
    protected string $pivotAlias;

    /**
     * 中间表别名序号.
     */
    protected static int $pivotAliasSequence = 0;

    public function __construct(
        Model $parent,
        string $modelClass,
        protected string $middleClass,
        string $foreignKey,
        string $localKey
    ) {
        parent::__construct($parent, $modelClass, $foreignKey, $localKey);

        $this->pivotAlias = 'pivot_' . (++self::$pivotAliasSequence);
    }

    /**
     * 获取父模型关联键值
     */
    public function getParentKeyValue(): mixed
    {
        return $this->parent->getPrimaryValue();
    }

    /**
     * 指定要读取的中间表字段.
     * @param array<mixed>|string ...$columns
     */
    public function withPivot(array|string ...$columns): self
    {
        foreach ($columns as $column) {
            foreach ((array) $column as $item) {
                if (! in_array($item, $this->pivotColumns, true)) {
                    $this->pivotColumns[] = $item;
                }
            }
        }

        return $this;
    }

    /**
     * 中间表查询条件.
     * @param array<mixed>|string $column
     */
    public function wherePivot(array|string $column, mixed $value = null): self
    {
        $conditions = is_array($column) ? $column : [$column => $value];

        foreach ($conditions as $field => $val) {
            $this->pivotWheres[] = [$field, $val];

            if ($this->initQuery) {
                $this->query->where($this->pivotAlias . '.' . $field, $val);
            }
        }

        return $this;
    }

    /**
     * 自定义中间表关联名.
     */
    public function as(string $name): self
    {
        $this->pivotRelation = $name;

        return $this;
    }

    /**
     * 预载入约束
     */
    public function addEagerConstraints(CollectionInterface $models): void
    {
        $values = [];

        foreach ($models as $model) {
            $value = $model->getPrimaryValue();

            if ($value !== null && ! in_array($value, $values, true)) {
                $values[] = $value;
            }
        }

        if (empty($values)) {
            $this->getQuery()->whereRaw('1 = 0');
            return;
        }

        $this->getQuery()->whereIn($this->pivotAlias . '.' . $this->localKey, $values);
    }

    /**
     * 回填预载入结果.
     * @param array<mixed> $models
     */
    public function match(array $models, CollectionInterface $results, string $relation): void
    {
        $dictionary = [];

        foreach ($results as $result) {
            $parentId = $result->getDataValue('pivot__' . $this->localKey);
            $dictionary[$parentId][] = $this->hydratePivot($result);
        }

        foreach ($models as $model) {
            $model->setRelation(
                $relation,
                $this->newModelCollection($dictionary[$model->getPrimaryValue()] ?? [])
            );
        }
    }

    /**
     * 获取关联数据.
     */
    public function getRelation(): CollectionInterface
    {
        if ($this->getParentKeyValue() === null) {
            return $this->newModelCollection();
        }

        return $this->get();
    }

    /**
     * 查询关联数据（中间表字段自动挂载）.
     */
    public function get(): CollectionInterface
    {
        $collect = $this->query()->get();
        $collect->each(fn (Model $model) => $this->hydratePivot($model));

        return $collect;
    }

    /**
     * 查询单条关联数据（中间表字段自动挂载）.
     */
    public function first(): ?Model
    {
        /** @var null|Model $model */
        $model = $this->query()->first();

        return $model === null ? null : $this->hydratePivot($model);
    }

    /**
     * 向中间表中附加数据.
     * @param array<mixed> $pivot
     * @return array<mixed>|Pivot
     */
    public function save(mixed $data, array $pivot = []): array|Pivot
    {
        return $this->attach($data, $pivot);
    }

    /**
     * 向中间表中附加数据.
     * @param array<mixed> $pivot
     * @return Pivot|Pivot[]
     */
    public function attach(mixed $data, array $pivot = []): array|Pivot
    {
        $id = null;
        if (is_array($data)) {
            if (Arr::isList($data)) {
                $id = $data;
            } else {
                $model = $this->newModel($data);
                $model->save();
                $id = $model->getPrimaryValue();
            }
        } elseif (is_numeric($data) || is_string($data)) {
            $id = $data;
        } elseif ($data instanceof Model) {
            $id = $data->getPrimaryValue();
        }

        if (empty($id)) {
            throw new RuntimeException('miss relation data');
        }

        $pivot = array_merge($pivot, $this->pivotValues());
        $pivot[$this->localKey] = $this->parent->getPrimaryValue();
        $ids = (array) $id;
        $result = [];
        foreach ($ids as $id) {
            $pivot[$this->foreignKey] = $id;
            $newPivot = $this->newPivot($pivot);
            if ($newPivot->save()) {
                $result[] = $newPivot;
            }
        }

        if (count($result) == 1) {
            return current($result);
        }

        return $result;
    }

    /**
     * 仅当中间表不存在记录时才附加.
     * @param array<mixed> $pivot
     * @return Pivot|Pivot[]
     */
    public function attachIfNotExists(mixed $data, array $pivot = []): array|Pivot
    {
        $ids = $this->normalizeIds($data);

        if ($ids === null) {
            return $this->attach($data, $pivot);
        }

        $exists = $this->newPivotQuery()
            ->whereIn($this->foreignKey, $ids)
            ->pluck($this->foreignKey)
            ->toArray();

        $fresh = array_values(array_diff($ids, $exists));

        if (empty($fresh)) {
            return [];
        }

        return $this->attach($fresh, $pivot);
    }

    /**
     * 是否存在关联数据.
     */
    public function attached(mixed $data): ?Pivot
    {
        if ($data instanceof Model) {
            $id = $data->getPrimaryValue();
        } else {
            $id = $data;
        }

        $pivot = $this->newPivotQuery()->where($this->foreignKey, $id)->first();

        return $pivot instanceof Pivot ? $pivot : null;
    }

    /**
     * 解除关联中间表的数据.
     * @param bool $relationDel 是否同时删除关联表数据
     */
    public function detach(mixed $data = null, bool $relationDel = false): int
    {
        $id = null;
        if (is_array($data) || is_string($data) || is_numeric($data)) {
            $id = $data;
        } elseif ($data instanceof Model) {
            $id = $data->getPrimaryValue();
        }

        $emptyId = empty($id);
        $query = $this->newPivotQuery();

        if (! $emptyId) {
            is_array($id) ? $query->whereIn($this->foreignKey, $id) : $query->where($this->foreignKey, $id);
        }

        $result = $query->delete();

        if (! $emptyId && $relationDel && method_exists($this->modelClass, 'destroy')) {
            $this->modelClass::destroy($id);
        }

        return $result;
    }

    /**
     * @param array<mixed> $where
     */
    public function belongsToManyQuery(array $where = []): QueryInterface
    {
        $model = $this->newModel();
        $pivot = $this->newPivot();
        $table = $model->getTable();
        $alias = $this->getRelatedReference();

        $pivotFields = [
            $this->pivotAlias . '.' . $this->foreignKey . ' pivot__' . $this->foreignKey,
            $this->pivotAlias . '.' . $this->localKey . ' pivot__' . $this->localKey,
        ];

        foreach ($this->pivotColumns as $column) {
            $pivotFields[] = $this->pivotAlias . '.' . $column . ' pivot__' . $column;
        }

        $field = sprintf(
            '%s,%s',
            $this->getQueryField($alias),
            implode(',', $pivotFields)
        );

        $query = $model->newQuery()->alias([$table => $alias])
            ->field($field)
            ->join([$pivot->getTable() => $this->pivotAlias], [$this->pivotAlias . '.' . $this->foreignKey, $alias . '.' . $model->getPrimaryKey()]);

        if (! empty($where)) {
            $query->where($where);
        }

        return $query;
    }

    /**
     * 设置关联表别名（自关联存在性查询）.
     */
    public function setRelatedAlias(string $alias): static
    {
        if ($this->relatedAlias === $alias) {
            return $this;
        }

        $this->relatedAlias = $alias;

        if ($this->initQuery) {
            $this->rebuildQuery();
        }

        return $this;
    }

    /**
     * 数据同步.
     * @param array<mixed> $ids
     * @return array<mixed>
     */
    public function sync(array $ids, bool $detaching = true): array
    {
        $changes = [
            'attached' => [],
            'detached' => [],
            'updated' => [],
        ];

        $current = $this->newPivotQuery()
            ->pluck($this->foreignKey)
            ->toArray();
        $records = [];

        foreach ($ids as $key => $value) {
            if (! is_array($value)) {
                $records[$value] = [];
            } else {
                $records[$key] = $value;
            }
        }

        $detach = array_diff($current, array_keys($records));

        if ($detaching && count($detach) > 0) {
            $this->detach($detach);
            $changes['detached'] = $detach;
        }

        foreach ($records as $id => $attributes) {
            if (! in_array($id, $current)) {
                $this->attach($id, $attributes);
                $changes['attached'][] = $id;
            } elseif (count($attributes) > 0) {
                $this->newPivotQuery()
                    ->where($this->foreignKey, $id)
                    ->update($attributes);
                $changes['updated'][] = $id;
            }
        }

        return $changes;
    }

    /**
     * 同步但不解除已有数据.
     * @param array<mixed> $ids
     * @return array<mixed>
     */
    public function syncWithoutDetaching(array $ids): array
    {
        return $this->sync($ids, false);
    }

    /**
     * 切换关联（存在则解除，不存在则附加）.
     * @return array<mixed>
     */
    public function toggle(mixed $ids): array
    {
        $ids = is_array($ids) ? array_values($ids) : [$ids];

        $current = $this->newPivotQuery()
            ->pluck($this->foreignKey)
            ->toArray();

        $attached = array_values(array_diff($ids, $current));
        $detached = array_values(array_intersect($ids, $current));

        if (! empty($attached)) {
            $this->attach($attached);
        }

        if (! empty($detached)) {
            $this->detach($detached);
        }

        return ['attached' => $attached, 'detached' => $detached];
    }

    /**
     * 实例化中间模型.
     * @param array<mixed> $data
     */
    public function newPivot(array $data = []): Pivot
    {
        if (! class_exists($this->middleClass)) {
            return new Pivot($data, $this->middleClass);
        }

        return new $this->middleClass($data);
    }

    /**
     * 初始化关联查询（与父模型无关的 join / field）.
     */
    protected function initQuery(): void
    {
        $this->query = $this->belongsToManyQuery();

        foreach ($this->pivotWheres as $where) {
            $this->query->where($this->pivotAlias . '.' . $where[0], $where[1]);
        }
    }

    /**
     * 父键约束
     */
    protected function addConstraints(): void
    {
        $value = $this->getParentKeyValue();

        if ($value === null) {
            $this->query->setOptions(['empty_relation' => true], true);
            return;
        }

        $this->query->where($this->pivotAlias . '.' . $this->localKey, $value);
    }

    /**
     * 存在性查询列.
     * @return array<mixed>
     */
    protected function getExistenceColumns(string $outerTable): array
    {
        return [$this->pivotAlias . '.' . $this->localKey, $outerTable . '.' . $this->parent->getPrimaryKey()];
    }

    /**
     * 别名已在 join 与字段中应用，这里不需要重复处理.
     */
    protected function applyRelatedAlias(QueryInterface $query): void
    {
    }

    /**
     * 使用新别名重建查询（保留已应用的查询条件）.
     */
    protected function rebuildQuery(): void
    {
        $options = $this->query->getOptions();

        $this->query = $this->belongsToManyQuery();

        foreach (['where', 'having', 'group', 'order', 'limit', 'offset', 'union'] as $key) {
            if (! empty($options[$key])) {
                $this->query->setOptions([$key => $options[$key]], true);
            }
        }
    }

    /**
     * 把中间表字段挂到模型上.
     */
    protected function hydratePivot(Model $model): Model
    {
        $pivot = [];

        foreach ($model->getData() as $field => $value) {
            if (! str_contains($field, '__')) {
                continue;
            }

            [$name, $attr] = explode('__', $field);

            if ($name === 'pivot') {
                $pivot[$attr] = $value;
            }

            unset($model->{$field});
        }

        $model->setRelation($this->pivotRelation ?? 'pivot', $this->newPivot($pivot));

        return $model;
    }

    /**
     * 中间表固定查询条件（多态等场景覆写）.
     * @return array<mixed>
     */
    protected function pivotConditions(): array
    {
        return [];
    }

    /**
     * 中间表固定写入字段（多态等场景覆写）.
     * @return array<mixed>
     */
    protected function pivotValues(): array
    {
        return [];
    }

    /**
     * 新建带父级条件的中间表查询.
     */
    protected function newPivotQuery(): QueryInterface
    {
        $query = $this->newPivot()->newQuery();

        $query->where($this->localKey, $this->parent->getPrimaryValue());

        foreach ($this->pivotConditions() as $field => $value) {
            $query->where($field, $value);
        }

        return $query;
    }

    /**
     * 提取 id 集合.
     * @return null|array<mixed>
     */
    protected function normalizeIds(mixed $data): ?array
    {
        if ($data instanceof Model) {
            return [$data->getPrimaryValue()];
        }

        if (is_array($data)) {
            return Arr::isList($data) ? array_values($data) : null;
        }

        if (is_numeric($data) || is_string($data)) {
            return [$data];
        }

        return null;
    }
}
