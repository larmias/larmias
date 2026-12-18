<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use InvalidArgumentException;
use Larmias\Database\Model;
use Larmias\Database\Model\Collection;
use Larmias\Database\Model\Contracts\CollectionInterface;
use Larmias\Database\Model\Contracts\QueryInterface;
use RuntimeException;

use function array_key_first;
use function array_unique;
use function array_values;
use function is_array;

/**
 * 多态反向关联（父模型持有类型 + 主键）.
 *
 * 例：Comment morphTo commentable → Post / Video
 */
class MorphTo extends Relation
{
    /**
     * 预载入分组：[类型 => [主键...]].
     * @var array<mixed>
     */
    protected array $eagerKeys = [];

    /**
     * @param string $morphTypeField 类型字段
     * @param string $morphIdField 主键字段
     */
    public function __construct(Model $parent, protected string $morphTypeField, protected string $morphIdField)
    {
        $this->parent = $parent;
        $this->foreignKey = $morphIdField;
        $this->localKey = 'id';
    }

    /**
     * 父模型关联键值
     */
    public function getParentKeyValue(): mixed
    {
        return $this->parent->getDataValue($this->morphIdField);
    }

    /**
     * 父模型的多态类型值
     */
    public function getMorphTypeValue(): ?string
    {
        $value = $this->parent->getDataValue($this->morphTypeField);

        return $value === null || $value === '' ? null : (string) $value;
    }

    /**
     * 解析出的关联模型类.
     */
    public function resolvedMorphClass(): ?string
    {
        $type = $this->getMorphTypeValue();

        return $type === null ? null : Model::resolveMorphClass($type);
    }

    /**
     * 获取未应用父键约束的查询.
     */
    public function getQuery(): QueryInterface
    {
        if (! isset($this->query)) {
            $class = $this->resolvedMorphClass();

            if ($class === null) {
                throw new InvalidArgumentException('morphTo 未解析到类型，无法直接构建查询（预载入不支持闭包约束）');
            }

            $this->modelClass = $class;
            $model = new $class();
            $this->localKey = $model->getPrimaryKey();
            $this->query = $model->newQuery();
        }

        return $this->query;
    }

    /**
     * 获取已应用父键约束的查询.
     */
    public function query(): QueryInterface
    {
        $query = $this->getQuery();

        if (! $this->constraintsApplied) {
            $this->constraintsApplied = true;
            $this->addConstraints();
        }

        return $query;
    }

    /**
     * 关联表名.
     */
    public function getRelatedTable(): string
    {
        $class = $this->resolvedMorphClass();

        if ($class === null) {
            return '';
        }

        $table = (new $class())->newQuery()->getTable();

        return is_array($table) ? (string) array_key_first($table) : $table;
    }

    /**
     * 存在性查询不支持
     */
    public function getRelationExistenceQuery(string $outerTable): QueryInterface
    {
        throw new InvalidArgumentException('morphTo 不支持 has/withCount，请对具体类型使用 has');
    }

    /**
     * 预载入约束：按类型分组.
     */
    public function addEagerConstraints(CollectionInterface $models): void
    {
        $this->eagerKeys = [];

        foreach ($models as $model) {
            $type = $model->getDataValue($this->morphTypeField);
            $id = $model->getDataValue($this->morphIdField);

            if ($type === null || $type === '' || $id === null) {
                continue;
            }

            $this->eagerKeys[(string) $type][] = $id;
        }
    }

    /**
     * 执行预载入（每种类型一次查询）.
     */
    public function getEager(): CollectionInterface
    {
        $result = $this->newModelCollection();

        foreach ($this->eagerKeys as $type => $ids) {
            $class = Model::resolveMorphClass((string) $type);
            $model = new $class();
            $models = $model->newQuery()
                ->whereIn($model->getPrimaryKey(), array_values(array_unique($ids)))
                ->get();

            foreach ($models as $item) {
                $result->push($item);
            }
        }

        return $result;
    }

    /**
     * 回填预载入结果.
     * @param array<mixed> $models
     */
    public function match(array $models, CollectionInterface $results, string $relation): void
    {
        $dictionary = [];

        foreach ($results as $result) {
            $dictionary[$result::class][$result->getPrimaryValue()] = $result;
        }

        foreach ($models as $model) {
            $type = $model->getDataValue($this->morphTypeField);
            $id = $model->getDataValue($this->morphIdField);
            $class = $type === null || $type === '' ? null : Model::resolveMorphClass((string) $type);

            $model->setRelation(
                $relation,
                $class !== null && $id !== null ? ($dictionary[$class][$id] ?? null) : null
            );
        }
    }

    /**
     * 获取关联数据.
     */
    public function getRelation(): ?Model
    {
        if ($this->resolvedMorphClass() === null || $this->getParentKeyValue() === null) {
            return null;
        }

        /* @var null|Model $model */
        return $this->query()->first();
    }

    /**
     * 嵌套解析使用（morphTo 不支持嵌套）.
     * @param array<mixed> $data
     */
    public function newRelationModel(array $data = []): Model
    {
        $class = $this->resolvedMorphClass();

        if ($class === null) {
            throw new RuntimeException('morphTo 未解析到类型');
        }

        return new $class($data);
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

        $this->getQuery()->where($this->localKey, $value);
    }

    /**
     * 存在性列（不支持）.
     * @return array<mixed>
     */
    protected function getExistenceColumns(string $outerTable): array
    {
        throw new InvalidArgumentException('morphTo 不支持 has/withCount');
    }

    /**
     * 实例化模型集合（多态结果是异构模型）.
     * @param array<mixed> $items
     */
    protected function newModelCollection(array $items = []): CollectionInterface
    {
        return new Collection($items);
    }
}
