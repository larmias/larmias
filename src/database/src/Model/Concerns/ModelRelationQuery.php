<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Concerns;

use Closure;
use InvalidArgumentException;
use Larmias\Database\Entity\Expression;
use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CollectionInterface;
use Larmias\Database\Model\Contracts\QueryInterface;
use Larmias\Database\Model\Relations\Relation;
use Larmias\Database\Query\BaseQuery;
use Larmias\Stringable\Str;

use function array_key_first;
use function array_shift;
use function end;
use function explode;
use function in_array;
use function is_array;
use function is_string;

trait ModelRelationQuery
{
    /**
     * @var Model
     */
    protected Model $model;

    /**
     * 设置查询模型
     * @param Model $model
     * @return static
     */
    public function setModel(Model $model): self
    {
        $this->model = $model;
        return $this;
    }

    /**
     * 获取查询模型
     * @return Model
     */
    public function getModel(): Model
    {
        return $this->model;
    }

    /**
     * 关联预载入
     * @param array|string $with
     * @return static
     */
    public function with(array|string $with): self
    {
        $this->setOptions(['with' => $with], true);
        return $this;
    }

    /**
     * 是否存在关联（EXISTS 子查询）
     * @param array|string $relation
     * @param string $operator
     * @param int $count
     * @param string $logic
     * @return static
     */
    public function has(array|string $relation, string $operator = '>=', int $count = 1, string $logic = 'AND'): static
    {
        foreach ($this->normalizeRelationNames($relation) as $name) {
            $this->addRelationExistence($name, null, $logic, $operator, $count, false);
        }

        return $this;
    }

    /**
     * @param array|string $relation
     * @param string $operator
     * @param int $count
     * @return static
     */
    public function orHas(array|string $relation, string $operator = '>=', int $count = 1): static
    {
        return $this->has($relation, $operator, $count, 'OR');
    }

    /**
     * 是否不存在关联（NOT EXISTS 子查询）
     * @param array|string $relation
     * @param string $logic
     * @return static
     */
    public function doesntHave(array|string $relation, string $logic = 'AND'): static
    {
        foreach ($this->normalizeRelationNames($relation) as $name) {
            $this->addRelationExistence($name, null, $logic, '>=', 1, true);
        }

        return $this;
    }

    /**
     * @param array|string $relation
     * @return static
     */
    public function orDoesntHave(array|string $relation): static
    {
        return $this->doesntHave($relation, 'OR');
    }

    /**
     * 带条件的关联存在性查询
     * @param array|string $relation
     * @param Closure|null $callback
     * @param string $operator
     * @param int $count
     * @param string $logic
     * @return static
     */
    public function whereHas(array|string $relation, ?Closure $callback = null, string $operator = '>=', int $count = 1, string $logic = 'AND'): static
    {
        foreach ($this->normalizeRelationNames($relation) as $name) {
            $this->addRelationExistence($name, $callback, $logic, $operator, $count, false);
        }

        return $this;
    }

    /**
     * @param array|string $relation
     * @param Closure|null $callback
     * @param string $operator
     * @param int $count
     * @return static
     */
    public function orWhereHas(array|string $relation, ?Closure $callback = null, string $operator = '>=', int $count = 1): static
    {
        return $this->whereHas($relation, $callback, $operator, $count, 'OR');
    }

    /**
     * 带条件的关联不存在查询
     * @param array|string $relation
     * @param Closure|null $callback
     * @param string $logic
     * @return static
     */
    public function whereDoesntHave(array|string $relation, ?Closure $callback = null, string $logic = 'AND'): static
    {
        foreach ($this->normalizeRelationNames($relation) as $name) {
            $this->addRelationExistence($name, $callback, $logic, '>=', 1, true);
        }

        return $this;
    }

    /**
     * @param array|string $relation
     * @param Closure|null $callback
     * @return static
     */
    public function orWhereDoesntHave(array|string $relation, ?Closure $callback = null): static
    {
        return $this->whereDoesntHave($relation, $callback, 'OR');
    }

    /**
     * 统计关联数量（子查询字段）
     * @param array|string $relations
     * @return static
     */
    public function withCount(array|string $relations): static
    {
        if (is_string($relations)) {
            $relations = explode(',', $relations);
        }

        if (empty($this->getOptions()['field'])) {
            $this->field('*');
        }

        foreach ($relations as $key => $value) {
            $path = is_string($key) ? $key : $value;
            $alias = is_string($key) ? $value : Str::snake($this->lastRelationSegment($path)) . '_count';

            $query = $this->buildRelationCountQuery($path);
            $query->setOptions(['field' => [new Expression('count(*)')]], true);

            $sub = $this->buildSubQueryExpression($query);
            $this->fieldRaw($sub->getValue() . ' AS ' . $alias, $sub->getBindings());
        }

        return $this;
    }

    /**
     * 构建关联计数查询（支持 a.b 嵌套，统计最深一层）
     * @param string $path
     * @return QueryInterface
     */
    protected function buildRelationCountQuery(string $path): QueryInterface
    {
        $levels = $this->buildRelationChain($path);
        $count = count($levels);
        $last = $levels[$count - 1];

        /** @var Relation $lastRelation */
        $lastRelation = $last['relation'];
        $query = $lastRelation->getQuery();

        if ($count === 1) {
            [$relatedColumn, $parentColumn] = $lastRelation->getCorrelationColumns($this->getOuterTableReference());
            return $query->whereColumn($relatedColumn, $parentColumn);
        }

        $ancestor = $this->buildRelationCountAncestor($levels, $count - 2, $this->getOuterTableReference());
        $sub = $this->buildSubQueryExpression($ancestor);

        return $query->where(new Expression('EXISTS ' . $sub->getValue(), $sub->getBindings()), 'AND');
    }

    /**
     * 构建计数查询的上级 EXISTS 子查询
     * @param array $levels
     * @param int $index
     * @param string $outerRef
     * @return QueryInterface
     */
    protected function buildRelationCountAncestor(array $levels, int $index, string $outerRef): QueryInterface
    {
        /** @var Relation $relation */
        $relation = $levels[$index]['relation'];
        $query = $relation->getQuery();

        if ($index === 0) {
            [$relatedColumn, $parentColumn] = $relation->getCorrelationColumns($outerRef);
            $query->whereColumn($relatedColumn, $parentColumn);
        } else {
            $nested = $this->buildRelationCountAncestor($levels, $index - 1, $outerRef);
            $sub = $this->buildSubQueryExpression($nested);
            $query->where(new Expression('EXISTS ' . $sub->getValue(), $sub->getBindings()), 'AND');
        }

        /** @var Relation $deeper */
        $deeper = $levels[$index + 1]['relation'];
        [$deeperRelated, $deeperParent] = $deeper->getCorrelationColumns($levels[$index]['ref']);

        return $query->whereColumn($deeperRelated, $deeperParent);
    }

    /**
     * 解析关联链（含自关联别名处理）
     * @param string $path
     * @return array
     */
    protected function buildRelationChain(string $path): array
    {
        $segments = explode('.', $path);
        $usedRefs = [$this->getOuterTableReference()];
        $levels = [];
        $model = $this->model;

        foreach ($segments as $name) {
            $relation = $model->{$name}();

            if (!$relation instanceof Relation) {
                throw new InvalidArgumentException('relation not exists: ' . $name);
            }

            $relatedRef = $relation->getRelatedTable();

            if (in_array($relatedRef, $usedRefs, true)) {
                $relatedRef = $this->makeRelationAlias($relatedRef, $usedRefs);
                $relation->setRelatedAlias($relatedRef);
            }

            $usedRefs[] = $relatedRef;
            $levels[] = ['relation' => $relation, 'ref' => $relatedRef];

            $model = $relation->newRelationModel();
        }

        return $levels;
    }

    /**
     * 取关联路径最后一段
     * @param string $path
     * @return string
     */
    protected function lastRelationSegment(string $path): string
    {
        $segments = explode('.', $path);

        return (string)end($segments);
    }

    /**
     * 是否设置了关联预载入
     * @return bool
     */
    protected function isModelWithSet(): bool
    {
        return !empty($this->getOptions()['with']);
    }

    /**
     * 预载入查询
     * @param CollectionInterface $resultSet
     * @return CollectionInterface
     */
    protected function modelWithQuery(CollectionInterface $resultSet): CollectionInterface
    {
        return $this->model->eagerLoad($resultSet, $this->getOptions()['with']);
    }

    /**
     * 添加关联存在性条件
     * @param string $path
     * @param Closure|null $callback
     * @param string $logic
     * @param string $operator
     * @param int $count
     * @param bool $not
     * @return void
     */
    protected function addRelationExistence(string $path, ?Closure $callback, string $logic, string $operator, int $count, bool $not): void
    {
        $this->assertRelationOperator($operator);

        $existence = $this->buildRelationExistenceQuery($path, $callback);

        if ($not || ($operator === '>=' && $count === 1)) {
            $sub = $this->buildSubQueryExpression($existence);
            $this->where(
                new Expression(($not ? 'NOT EXISTS ' : 'EXISTS ') . $sub->getValue(), $sub->getBindings()),
                'AND',
                null,
                $logic
            );

            return;
        }

        $existence->setOptions(['field' => [new Expression('count(*)')]], true);
        $sub = $this->buildSubQueryExpression($existence);
        $this->where(
            new Expression($sub->getValue() . ' ' . $operator . ' ' . $count, $sub->getBindings()),
            'AND',
            null,
            $logic
        );
    }

    /**
     * 构建关联存在性查询
     * @param string $path
     * @param Closure|null $callback
     * @return QueryInterface
     */
    protected function buildRelationExistenceQuery(string $path, ?Closure $callback = null): QueryInterface
    {
        $segments = explode('.', $path);
        $name = array_shift($segments);
        $outerRef = $this->getOuterTableReference();

        return $this->buildRelationExistenceLevel($this->model, $name, $segments, $outerRef, [$outerRef], $callback);
    }

    /**
     * @param Model $model
     * @param string $name
     * @param array $rest
     * @param string $outerRef
     * @param array $usedRefs
     * @param Closure|null $callback
     * @return QueryInterface
     */
    protected function buildRelationExistenceLevel(Model $model, string $name, array $rest, string $outerRef, array $usedRefs, ?Closure $callback): QueryInterface
    {
        $relation = $model->{$name}();

        if (!$relation instanceof Relation) {
            throw new InvalidArgumentException('relation not exists: ' . $name);
        }

        $relatedRef = $relation->getRelatedTable();

        if (in_array($relatedRef, $usedRefs, true)) {
            $relatedRef = $this->makeRelationAlias($relatedRef, $usedRefs);
            $relation->setRelatedAlias($relatedRef);
        }

        $query = $relation->getRelationExistenceQuery($outerRef);

        if (empty($rest)) {
            if ($callback) {
                $callback($query);
            }

            return $query;
        }

        $nextName = array_shift($rest);
        $nextModel = $relation->newRelationModel();
        $nested = $this->buildRelationExistenceLevel(
            $nextModel,
            $nextName,
            $rest,
            $relatedRef,
            array_merge($usedRefs, [$relatedRef]),
            $callback
        );

        $sub = $this->buildSubQueryExpression($nested);
        $query->where(new Expression('EXISTS ' . $sub->getValue(), $sub->getBindings()), 'AND');

        return $query;
    }

    /**
     * 把子查询转为保留占位符的表达式（绑定按序合并）
     * @param QueryInterface $query
     * @return Expression
     */
    protected function buildSubQueryExpression(QueryInterface $query): Expression
    {
        $prepare = $query->buildPrepare();

        return new Expression('( ' . $prepare->getSql() . ' )', $prepare->getBindings());
    }

    /**
     * 获取外层表引用（有别名时用别名）
     * @return string
     */
    protected function getOuterTableReference(): string
    {
        $table = $this->getTable();

        if (is_array($table)) {
            $table = (string)array_key_first($table);
        }

        $alias = $this->getOptions()['alias'][$table] ?? null;

        return $alias ?: $table;
    }

    /**
     * 生成不冲突的关联表别名
     * @param string $table
     * @param array $usedRefs
     * @return string
     */
    protected function makeRelationAlias(string $table, array $usedRefs): string
    {
        $index = 1;

        do {
            $alias = $table . '_' . $index++;
        } while (in_array($alias, $usedRefs, true));

        return $alias;
    }

    /**
     * @param array|string $relation
     * @return array
     */
    protected function normalizeRelationNames(array|string $relation): array
    {
        return is_string($relation) ? explode(',', $relation) : $relation;
    }

    /**
     * @param string $operator
     * @return void
     */
    protected function assertRelationOperator(string $operator): void
    {
        if (!in_array($operator, ['>=', '>', '=', '<', '<=', '<>', '!='], true)) {
            throw new InvalidArgumentException('invalid relation count operator: ' . $operator);
        }
    }

    /**
     * 返回模型集合
     * @param array $items
     * @return CollectionInterface
     */
    public function toModelCollection(array $items): CollectionInterface
    {
        $resultSet = $this->model->newCollection($items);
        $resultSet = $resultSet->map(function ($item) {
            if ($item instanceof $this->model) {
                return $item;
            }

            if ($this->model instanceof Model\Pivot) {
                return new Model\Pivot($item, $this->model->newQuery()->getName());
            }

            $model = $this->model::make($item);
            $model->fireEvent('retrieved');

            return $model;
        });

        if ($this->isModelWithSet()) {
            return $this->modelWithQuery($resultSet);
        }

        return $resultSet;
    }
}
