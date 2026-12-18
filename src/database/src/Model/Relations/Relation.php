<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CollectionInterface;
use Larmias\Database\Model\Contracts\QueryInterface;
use Larmias\Database\ModelIDE;

use function array_key_first;
use function in_array;
use function is_array;
use function is_string;

/**
 * 关联基类.
 *
 * 查询分三步：initQuery（与父模型无关的准备，如 join/field）→ addConstraints（父键约束，懒加载用）
 * → addEagerConstraints（批量预载入约束）+ match（回填结果）。
 *
 * @method QueryInterface with(array|string $with)
 * @mixin ModelIDE
 */
abstract class Relation
{
    /**
     * 父级模型.
     */
    protected Model $parent;

    protected QueryInterface $query;

    /**
     * 关联模型类名.
     */
    protected string $modelClass;

    /**
     * 关联外键.
     */
    protected string $foreignKey;

    /**
     * 关联主键.
     */
    protected string $localKey;

    /**
     * 是否已初始化查询.
     */
    protected bool $initQuery = false;

    /**
     * 是否已应用父键约束
     */
    protected bool $constraintsApplied = false;

    /**
     * 关联模型表名缓存.
     */
    protected ?string $relatedTable = null;

    /**
     * 关联表在存在性查询中使用的别名.
     */
    protected ?string $relatedAlias = null;

    public function __construct(Model $parent, string $modelClass, string $foreignKey, string $localKey)
    {
        $this->parent = $parent;
        $this->modelClass = $modelClass;
        $this->foreignKey = $foreignKey;
        $this->localKey = $localKey;
        $this->query = $this->newModel()->newQuery();
    }

    /**
     * @param array<mixed> $args
     */
    public function __call(string $method, array $args): mixed
    {
        $query = $this->query();

        $result = $query->{$method}(...$args);

        if ($result === $query) {
            return $this;
        }

        return $result;
    }

    public function getParent(): Model
    {
        return $this->parent;
    }

    public function setParent(Model $parent): void
    {
        $this->parent = $parent;
    }

    public function getModelClass(): string
    {
        return $this->modelClass;
    }

    public function setModelClass(string $modelClass): void
    {
        $this->modelClass = $modelClass;
    }

    public function getForeignKey(): string
    {
        return $this->foreignKey;
    }

    public function setForeignKey(string $foreignKey): void
    {
        $this->foreignKey = $foreignKey;
    }

    public function getLocalKey(): string
    {
        return $this->localKey;
    }

    public function setLocalKey(string $localKey): void
    {
        $this->localKey = $localKey;
    }

    /**
     * 应用预载入约束（whereIn 父键集合）.
     */
    abstract public function addEagerConstraints(CollectionInterface $models): void;

    /**
     * 把预载入结果回填到父模型.
     * @param array<mixed> $models
     */
    abstract public function match(array $models, CollectionInterface $results, string $relation): void;

    /**
     * 获取关联数据（由具体关联类型实现）.
     */
    public function getRelation(): mixed
    {
        return null;
    }

    /**
     * 获取父模型关联键值
     */
    abstract public function getParentKeyValue(): mixed;

    /**
     * 构建关联存在性查询（has / whereHas / withCount 使用）.
     * @param string $outerTable 外层表或其别名
     */
    public function getRelationExistenceQuery(string $outerTable): QueryInterface
    {
        $query = $this->getQuery();

        if ($this->relatedAlias !== null) {
            $this->applyRelatedAlias($query);
        }

        [$relatedColumn, $parentColumn] = $this->getExistenceColumns($outerTable);

        return $query->whereColumn($relatedColumn, $parentColumn);
    }

    /**
     * 设置关联表别名（存在性查询的自关联场景）.
     */
    public function setRelatedAlias(string $alias): static
    {
        $this->relatedAlias = $alias;

        return $this;
    }

    /**
     * 关联表在查询中的引用名.
     */
    public function getRelatedReference(): string
    {
        return $this->relatedAlias ?? $this->getRelatedTable();
    }

    /**
     * 获取关联与父级的相关列（供存在性 / 计数子查询使用）.
     * @return array<mixed>{0: string, 1: string}
     */
    public function getCorrelationColumns(string $outerTable): array
    {
        return $this->getExistenceColumns($outerTable);
    }

    /**
     * 关联模型表名.
     */
    public function getRelatedTable(): string
    {
        if ($this->relatedTable === null) {
            $table = $this->newModel()->newQuery()->getTable();

            if (is_array($table)) {
                $table = (string) array_key_first($table);
            }

            $this->relatedTable = $table;
        }

        return $this->relatedTable;
    }

    /**
     * 获取未应用父键约束的查询（预载入使用）.
     */
    public function getQuery(): QueryInterface
    {
        $this->initQueryOnce();

        // 自关联场景下关联列按别名引用，这里必须把别名同步到 FROM
        if ($this->relatedAlias !== null) {
            $this->applyRelatedAlias($this->query);
        }

        return $this->query;
    }

    /**
     * 执行预载入查询.
     */
    public function getEager(): CollectionInterface
    {
        return $this->getQuery()->get();
    }

    /**
     * 获取已应用父键约束的查询（懒加载使用）.
     */
    public function query(): QueryInterface
    {
        $this->initQueryOnce();

        if (! $this->constraintsApplied) {
            $this->constraintsApplied = true;
            $this->addConstraints();
        }

        return $this->query;
    }

    /**
     * 实例化关联模型（存在性查询嵌套使用）.
     * @param array<mixed> $data
     */
    public function newRelationModel(array $data = []): Model
    {
        return $this->newModel($data);
    }

    /**
     * 与父模型无关的查询准备（join、field、alias 等）.
     */
    protected function initQuery(): void
    {
    }

    /**
     * 应用父键约束（懒加载时使用）.
     */
    abstract protected function addConstraints(): void;

    /**
     * 存在性查询的关联列与父列.
     * @return array<mixed>{0: string, 1: string}
     */
    abstract protected function getExistenceColumns(string $outerTable): array;

    /**
     * 给关联查询应用表别名.
     */
    protected function applyRelatedAlias(QueryInterface $query): void
    {
        $query->alias([$this->getRelatedTable() => $this->relatedAlias]);
    }

    /**
     * 初始化查询（幂等）.
     */
    protected function initQueryOnce(): void
    {
        if ($this->initQuery) {
            return;
        }

        $this->initQuery();
        $this->initQuery = true;
    }

    protected function setForeignAttributes(Model $model): void
    {
        $model->setAttribute($this->foreignKey, $this->getParentKeyValue());
    }

    /**
     * 收集父模型的关联键集合.
     * @return array<mixed>
     */
    protected function collectKeyValues(CollectionInterface $models, string $key): array
    {
        $values = [];

        foreach ($models as $model) {
            $value = $model->getDataValue($key);

            if ($value === null || in_array($value, $values, true)) {
                continue;
            }

            $values[] = $value;
        }

        return $values;
    }

    /**
     * @return array<mixed>|string
     */
    protected function getQueryField(string $table): array|string
    {
        $fields = $this->query->getOptions()['field'] ?? [];
        return $this->getRelationQueryField($fields, $table);
    }

    /**
     * @param array<mixed>|string $fields
     * @return array<mixed>|string
     */
    protected function getRelationQueryField(array|string $fields, string $table): array|string
    {
        if (empty($fields) || $fields == '*' || ['*'] == $fields) {
            return $table . '.*';
        }

        if (is_string($fields)) {
            $fields = explode(',', $fields);
        }

        foreach ($fields as $key => $field) {
            if (! str_contains($field, '.')) {
                $fields[$key] = $table . '.' . $field;
            }
        }

        return $fields;
    }

    /**
     * 实例化模型.
     * @param array<mixed> $data
     */
    protected function newModel(array $data = []): Model
    {
        return new $this->modelClass($data);
    }

    /**
     * 实例化模型集合.
     * @param array<mixed> $items
     */
    protected function newModelCollection(array $items = []): CollectionInterface
    {
        return $this->newModel()->newCollection($items);
    }
}
