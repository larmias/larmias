<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Concerns;

use Closure;
use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CollectionInterface;
use Larmias\Database\Model\Relations\Relation;

use function array_merge;
use function count;
use function explode;
use function is_array;
use function is_string;

/**
 * 关联预载入
 *
 * @mixin Model
 */
trait EagerLoading
{
    /**
     * 预载入分批大小（避免超大 whereIn）
     * @var int
     */
    protected int $eagerLoadChunkSize = 500;

    /**
     * 预载入关联
     * @param array|string ...$relations
     * @return static
     */
    public function load(array|string ...$relations): self
    {
        $this->eagerLoad($this->newCollection([$this]), $this->combineRelations($relations));

        return $this;
    }

    /**
     * 仅预载入尚未加载的关联
     * @param array|string ...$relations
     * @return static
     */
    public function loadMissing(array|string ...$relations): self
    {
        $this->loadRelationTree(
            $this->newCollection([$this]),
            $this->parseEagerRelations($this->combineRelations($relations)),
            true
        );

        return $this;
    }

    /**
     * 对模型集合执行预载入
     * @param CollectionInterface $models
     * @param array|string $with
     * @return CollectionInterface
     */
    public function eagerLoad(CollectionInterface $models, array|string $with): CollectionInterface
    {
        $this->loadRelationTree($models, $this->parseEagerRelations($with), false);
        return $models;
    }

    private function loadRelationTree(CollectionInterface $models, array $tree, bool $missingOnly): void
    {
        foreach ($this->chunkModels($models) as $chunk) {
            foreach ($tree as $name => $node) {
                $pending = $missingOnly
                    ? $chunk->filter(fn(Model $model) => !$model->isRelationLoaded($name))
                    : $chunk;
                if ($pending->isNotEmpty()) {
                    $relation = $pending->first()->{$name}();
                    if (!$relation instanceof Relation) {
                        continue;
                    }
                    $relation->addEagerConstraints($pending);
                    foreach ($node['constraints'] as $constraint) {
                        $constraint($relation->getQuery());
                    }
                    $relation->match($pending->all(), $relation->getEager(), $name);
                }

                if ($node['children']) {
                    $groups = [];
                    foreach ($chunk as $parent) {
                        $related = $parent->getRelation($name);
                        foreach ($related instanceof CollectionInterface ? $related : [$related] as $child) {
                            if ($child instanceof Model) {
                                $groups[$child::class][spl_object_id($child)] = $child;
                            }
                        }
                    }
                    foreach ($groups as $children) {
                        $first = reset($children);
                        $first->loadRelationTree($first->newCollection($children), $node['children'], $missingOnly);
                    }
                }
            }
        }
    }

    /**
     * 按分块大小切分模型集合
     * @param CollectionInterface $models
     * @return CollectionInterface[]
     */
    protected function chunkModels(CollectionInterface $models): array
    {
        if ($this->eagerLoadChunkSize <= 0 || $models->count() <= $this->eagerLoadChunkSize) {
            return [$models];
        }

        return $models->chunk($this->eagerLoadChunkSize)->all();
    }

    /**
     * 解析预载入参数
     * @param array|string $with
     * @return array
     */
    public function parseEagerRelations(array|string $with): array
    {
        if (is_string($with)) {
            $with = explode(',', $with);
        }

        $tree = [];
        foreach ($with as $key => $value) {
            $path = is_int($key) ? $value : $key;
            $branch = &$tree;
            foreach (explode('.', $path) as $segment) {
                $branch[$segment] ??= ['constraints' => [], 'children' => []];
                $node = &$branch[$segment];
                $branch = &$node['children'];
            }
            if ($value instanceof Closure) {
                $node['constraints'][] = $value;
            } elseif (is_array($value)) {
                $branch = array_merge_recursive($branch, $this->parseEagerRelations($value));
            }
            unset($branch, $node);
        }
        return $tree;
    }

    /**
     * 合并多组预载入参数
     * @param array $relations
     * @return array
     */
    protected function combineRelations(array $relations): array
    {
        if (count($relations) === 1) {
            $relation = $relations[0];

            return is_string($relation) ? explode(',', $relation) : $relation;
        }

        $merged = [];

        foreach ($relations as $relation) {
            if (is_string($relation)) {
                foreach (explode(',', $relation) as $item) {
                    $merged[] = $item;
                }
                continue;
            }

            $merged = array_merge($merged, $relation);
        }

        return $merged;
    }
}
