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
 * 关联基类
 *
 * 查询分三步：initQuery（与父模型无关的准备，如 join/field）→ addConstraints（父键约束，懒加载用）
 * → addEagerConstraints（批量预载入约束）+ match（回填结果）。
 *
 * @method QueryInterface with(string|array $with)
 * @mixin ModelIDE
 */
abstract class Relation
{
    /**
     * 父级模型
     * @var Model
     */
    protected Model $parent;

    /**
     * @var QueryInterface
     */
    protected QueryInterface $query;

    /**
     * 关联模型类名
     * @var string
     */
    protected string $modelClass;

    /**
     * 关联外键
     * @var string
     */
    protected string $foreignKey;

    /**
     * 关联主键
     * @var string
     */
    protected string $localKey;

    /**
     * 是否已初始化查询
     * @var bool
     */
    protected bool $initQuery = false;

    /**
     * 是否已应用父键约束
     * @var bool
     */
    protected bool $constraintsApplied = false;

    /**
     * 关联模型表名缓存
     * @var string|null
     */
    protected ?string $relatedTable = null;

    /**
     * 关联表在存在性查询中使用的别名
     * @var string|null
     */
    protected ?string $relatedAlias = null;

    /**
     * @param Model $parent
     * @param string $modelClass
     * @param string $foreignKey
     * @param string $localKey
     */
    public function __construct(Model $parent, string $modelClass, string $foreignKey, string $localKey)
    {
        $this->parent = $parent;
        $this->modelClass = $modelClass;
        $this->foreignKey = $foreignKey;
        $this->localKey = $localKey;
        $this->query = $this->newModel()->newQuery();
    }

    /**
     * @return Model
     */
    public function getParent(): Model
    {
        return $this->parent;
    }

    /**
     * @param Model $parent
     */
    public function setParent(Model $parent): void
    {
        $this->parent = $parent;
    }

    /**
     * @return string
     */
    public function getModelClass(): string
    {
        return $this->modelClass;
    }

    /**
     * @param string $modelClass
     */
    public function setModelClass(string $modelClass): void
    {
        $this->modelClass = $modelClass;
    }

    /**
     * @return string
     */
    public function getForeignKey(): string
    {
        return $this->foreignKey;
    }

    /**
     * @param string $foreignKey
     */
    public function setForeignKey(string $foreignKey): void
    {
        $this->foreignKey = $foreignKey;
    }

    /**
     * @return string
     */
    public function getLocalKey(): string
    {
        return $this->localKey;
    }

    /**
     * @param string $localKey
     */
    public function setLocalKey(string $localKey): void
    {
        $this->localKey = $localKey;
    }

    /**
     * 与父模型无关的查询准备（join、field、alias 等）
     * @return void
     */
    protected function initQuery(): void
    {
    }

    /**
     * 应用父键约束（懒加载时使用）
     * @return void
     */
    abstract protected function addConstraints(): void;

    /**
     * 应用预载入约束（whereIn 父键集合）
     * @param CollectionInterface $models
     * @return void
     */
    abstract public function addEagerConstraints(CollectionInterface $models): void;

    /**
     * 把预载入结果回填到父模型
     * @param array $models
     * @param CollectionInterface $results
     * @param string $relation
     * @return void
     */
    abstract public function match(array $models, CollectionInterface $results, string $relation): void;

    /**
     * 获取父模型关联键值
     * @return mixed
     */
    abstract public function getParentKeyValue(): mixed;

    /**
     * 存在性查询的关联列与父列
     * @param string $outerTable
     * @return array{0: string, 1: string}
     */
    abstract protected function getExistenceColumns(string $outerTable): array;

    /**
     * 构建关联存在性查询（has / whereHas / withCount 使用）
     * @param string $outerTable 外层表或其别名
     * @return QueryInterface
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
     * 设置关联表别名（存在性查询的自关联场景）
     * @param string $alias
     * @return static
     */
    public function setRelatedAlias(string $alias): static
    {
        $this->relatedAlias = $alias;

        return $this;
    }

    /**
     * 关联表在查询中的引用名
     * @return string
     */
    public function getRelatedReference(): string
    {
        return $this->relatedAlias ?? $this->getRelatedTable();
    }

    /**
     * 给关联查询应用表别名
     * @param QueryInterface $query
     * @return void
     */
    protected function applyRelatedAlias(QueryInterface $query): void
    {
        $query->alias([$this->getRelatedTable() => $this->relatedAlias]);
    }

    /**
     * 获取关联与父级的相关列（供存在性 / 计数子查询使用）
     * @param string $outerTable
     * @return array{0: string, 1: string}
     */
    public function getCorrelationColumns(string $outerTable): array
    {
        return $this->getExistenceColumns($outerTable);
    }

    /**
     * 关联模型表名
     * @return string
     */
    public function getRelatedTable(): string
    {
        if ($this->relatedTable === null) {
            $table = $this->newModel()->newQuery()->getTable();

            if (is_array($table)) {
                $table = (string)array_key_first($table);
            }

            $this->relatedTable = $table;
        }

        return $this->relatedTable;
    }

    /**
     * 初始化查询（幂等）
     * @return void
     */
    protected function initQueryOnce(): void
    {
        if ($this->initQuery) {
            return;
        }

        $this->initQuery();
        $this->initQuery = true;
    }

    /**
     * 获取未应用父键约束的查询（预载入使用）
     * @return QueryInterface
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
     * 执行预载入查询
     * @return CollectionInterface
     */
    public function getEager(): CollectionInterface
    {
        return $this->getQuery()->get();
    }

    /**
     * 获取已应用父键约束的查询（懒加载使用）
     * @return QueryInterface
     */
    public function query(): QueryInterface
    {
        $this->initQueryOnce();

        if (!$this->constraintsApplied) {
            $this->constraintsApplied = true;
            $this->addConstraints();
        }

        return $this->query;
    }

    protected function setForeignAttributes(Model $model): void
    {
        $model->setAttribute($this->foreignKey, $this->getParentKeyValue());
    }

    /**
     * 收集父模型的关联键集合
     * @param CollectionInterface $models
     * @param string $key
     * @return array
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

    protected function getQueryField(string $table): string|array
    {
        $fields = $this->query->getOptions()['field'] ?? [];
        return $this->getRelationQueryField($fields, $table);
    }

    protected function getRelationQueryField(string|array $fields, string $table): string|array
    {
        if (empty($fields) || '*' == $fields || ['*'] == $fields) {
            return $table . '.*';
        }

        if (is_string($fields)) {
            $fields = explode(',', $fields);
        }

        foreach ($fields as $key => $field) {
            if (!str_contains($field, '.')) {
                $fields[$key] = $table . '.' . $field;
            }
        }

        return $fields;
    }

    /**
     * 实例化模型
     * @param array $data
     * @return Model
     */
    protected function newModel(array $data = []): Model
    {
        return new $this->modelClass($data);
    }

    /**
     * 实例化模型集合
     * @param array $items
     * @return CollectionInterface
     */
    protected function newModelCollection(array $items = []): CollectionInterface
    {
        return $this->newModel()->newCollection($items);
    }

    /**
     * 实例化关联模型（存在性查询嵌套使用）
     * @param array $data
     * @return Model
     */
    public function newRelationModel(array $data = []): Model
    {
        return $this->newModel($data);
    }

    /**
     * @param string $method
     * @param array $args
     * @return mixed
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
}
