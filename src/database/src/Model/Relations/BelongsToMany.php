<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Closure;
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
     * 需要额外读取的中间表字段
     * @var array
     */
    protected array $pivotColumns = [];

    /**
     * 中间表查询条件
     * @var array
     */
    protected array $pivotWheres = [];

    /**
     * 中间表关联名（as() 自定义）
     * @var string|null
     */
    protected ?string $pivotRelation = null;

    /**
     * 中间表 SQL 别名（每个关联实例唯一，避免嵌套遮蔽）
     * @var string
     */
    protected string $pivotAlias;

    /**
     * 中间表别名序号
     * @var int
     */
    protected static int $pivotAliasSequence = 0;

    /**
     * @param Model $parent
     * @param string $modelClass
     * @param string $middleClass
     * @param string $foreignKey
     * @param string $localKey
     */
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
     * @return mixed
     */
    public function getParentKeyValue(): mixed
    {
        return $this->parent->getPrimaryValue();
    }

    /**
     * 初始化关联查询（与父模型无关的 join / field）
     * @return void
     */
    protected function initQuery(): void
    {
        $this->query = $this->belongsToManyQuery();

        foreach ($this->pivotWheres as $where) {
            $this->query->where($this->pivotAlias . '.' . $where[0], $where[1]);
        }
    }

    /**
     * 指定要读取的中间表字段
     * @param string|array ...$columns
     * @return BelongsToMany
     */
    public function withPivot(string|array ...$columns): self
    {
        foreach ($columns as $column) {
            foreach ((array)$column as $item) {
                if (!in_array($item, $this->pivotColumns, true)) {
                    $this->pivotColumns[] = $item;
                }
            }
        }

        return $this;
    }

    /**
     * 中间表查询条件
     * @param string|array $column
     * @param mixed $value
     * @return BelongsToMany
     */
    public function wherePivot(string|array $column, mixed $value = null): self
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
     * 自定义中间表关联名
     * @param string $name
     * @return BelongsToMany
     */
    public function as(string $name): self
    {
        $this->pivotRelation = $name;

        return $this;
    }

    /**
     * 父键约束
     * @return void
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
     * 预载入约束
     * @param CollectionInterface $models
     * @return void
     */
    public function addEagerConstraints(CollectionInterface $models): void
    {
        $values = [];

        foreach ($models as $model) {
            $value = $model->getPrimaryValue();

            if ($value !== null && !in_array($value, $values, true)) {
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
     * 回填预载入结果
     * @param array $models
     * @param CollectionInterface $results
     * @param string $relation
     * @return void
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
     * 存在性查询列
     * @param string $outerTable
     * @return array
     */
    protected function getExistenceColumns(string $outerTable): array
    {
        return [$this->pivotAlias . '.' . $this->localKey, $outerTable . '.' . $this->parent->getPrimaryKey()];
    }

    /**
     * 获取关联数据
     * @return CollectionInterface
     */
    public function getRelation(): CollectionInterface
    {
        if ($this->getParentKeyValue() === null) {
            return $this->newModelCollection();
        }

        return $this->get();
    }

    /**
     * 查询关联数据（中间表字段自动挂载）
     * @return CollectionInterface
     */
    public function get(): CollectionInterface
    {
        $collect = $this->query()->get();
        $collect->each(fn(Model $model) => $this->hydratePivot($model));

        return $collect;
    }

    /**
     * 查询单条关联数据（中间表字段自动挂载）
     * @return Model|null
     */
    public function first(): ?Model
    {
        /** @var Model|null $model */
        $model = $this->query()->first();

        return $model === null ? null : $this->hydratePivot($model);
    }

    /**
     * 向中间表中附加数据
     * @param mixed $data
     * @param array $pivot
     * @return array|Pivot
     */
    public function save(mixed $data, array $pivot = []): array|Pivot
    {
        return $this->attach($data, $pivot);
    }

    /**
     * 向中间表中附加数据
     * @param mixed $data
     * @param array $pivot
     * @return Pivot[]|Pivot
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
        } else if (is_numeric($data) || is_string($data)) {
            $id = $data;
        } else if ($data instanceof Model) {
            $id = $data->getPrimaryValue();
        }

        if (empty($id)) {
            throw new RuntimeException('miss relation data');
        }

        $pivot = array_merge($pivot, $this->pivotValues());
        $pivot[$this->localKey] = $this->parent->getPrimaryValue();
        $ids = (array)$id;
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
     * 仅当中间表不存在记录时才附加
     * @param mixed $data
     * @param array $pivot
     * @return Pivot[]|Pivot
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
     * 是否存在关联数据
     * @param mixed $data
     * @return Pivot|null
     */
    public function attached(mixed $data): ?Pivot
    {
        if ($data instanceof Model) {
            $id = $data->getPrimaryValue();
        } else {
            $id = $data;
        }

        /** @var Pivot|null $pivot */
        $pivot = $this->newPivotQuery()->where($this->foreignKey, $id)->first();

        return $pivot;
    }

    /**
     * 解除关联中间表的数据
     * @param mixed|null $data
     * @param bool $relationDel 是否同时删除关联表数据
     * @return int
     */
    public function detach(mixed $data = null, bool $relationDel = false): int
    {
        $id = null;
        if (is_array($data) || is_string($data) || is_numeric($data)) {
            $id = $data;
        } else if ($data instanceof Model) {
            $id = $data->getPrimaryValue();
        }

        $emptyId = empty($id);
        $query = $this->newPivotQuery();

        if (!$emptyId) {
            is_array($id) ? $query->whereIn($this->foreignKey, $id) : $query->where($this->foreignKey, $id);
        }

        $result = $query->delete();

        if (!$emptyId && $relationDel && method_exists($this->modelClass, 'destroy')) {
            $this->modelClass::destroy($id);
        }

        return $result;
    }

    /**
     * @param array $where
     * @return QueryInterface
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

        if (!empty($where)) {
            $query->where($where);
        }

        return $query;
    }

    /**
     * 设置关联表别名（自关联存在性查询）
     * @param string $alias
     * @return static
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
     * 别名已在 join 与字段中应用，这里不需要重复处理
     * @param QueryInterface $query
     * @return void
     */
    protected function applyRelatedAlias(QueryInterface $query): void
    {
    }

    /**
     * 使用新别名重建查询（保留已应用的查询条件）
     * @return void
     */
    protected function rebuildQuery(): void
    {
        $options = $this->query->getOptions();

        $this->query = $this->belongsToManyQuery();

        foreach (['where', 'having', 'group', 'order', 'limit', 'offset', 'union'] as $key) {
            if (!empty($options[$key])) {
                $this->query->setOptions([$key => $options[$key]], true);
            }
        }
    }

    /**
     * 把中间表字段挂到模型上
     * @param Model $model
     * @return Model
     */
    protected function hydratePivot(Model $model): Model
    {
        $pivot = [];

        foreach ($model->getData() as $field => $value) {
            if (!str_contains($field, '__')) {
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
     * 数据同步
     * @param array $ids
     * @param bool $detaching
     * @return array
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
            if (!is_array($value)) {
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
            if (!in_array($id, $current)) {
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
     * 同步但不解除已有数据
     * @param array $ids
     * @return array
     */
    public function syncWithoutDetaching(array $ids): array
    {
        return $this->sync($ids, false);
    }

    /**
     * 切换关联（存在则解除，不存在则附加）
     * @param mixed $ids
     * @return array
     */
    public function toggle(mixed $ids): array
    {
        $ids = is_array($ids) ? array_values($ids) : [$ids];

        $current = $this->newPivotQuery()
            ->pluck($this->foreignKey)
            ->toArray();

        $attached = array_values(array_diff($ids, $current));
        $detached = array_values(array_intersect($ids, $current));

        if (!empty($attached)) {
            $this->attach($attached);
        }

        if (!empty($detached)) {
            $this->detach($detached);
        }

        return ['attached' => $attached, 'detached' => $detached];
    }

    /**
     * 中间表固定查询条件（多态等场景覆写）
     * @return array
     */
    protected function pivotConditions(): array
    {
        return [];
    }

    /**
     * 中间表固定写入字段（多态等场景覆写）
     * @return array
     */
    protected function pivotValues(): array
    {
        return [];
    }

    /**
     * 新建带父级条件的中间表查询
     * @return QueryInterface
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
     * 实例化中间模型
     * @param array $data
     * @return Pivot
     */
    public function newPivot(array $data = []): Pivot
    {
        if (!class_exists($this->middleClass)) {
            return new Pivot($data, $this->middleClass);
        }

        return new $this->middleClass($data);
    }

    /**
     * 提取 id 集合
     * @param mixed $data
     * @return array|null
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
