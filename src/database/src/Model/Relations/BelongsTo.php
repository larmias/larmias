<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CollectionInterface;

class BelongsTo extends OneToOne
{
    /**
     * 获取父模型关联键值
     * @return mixed
     */
    public function getParentKeyValue(): mixed
    {
        return $this->parent->getDataValue($this->foreignKey);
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

        $this->query->where($this->localKey, $value);
    }

    /**
     * 预载入约束
     * @param CollectionInterface $models
     * @return void
     */
    public function addEagerConstraints(CollectionInterface $models): void
    {
        $values = $this->collectKeyValues($models, $this->foreignKey);

        if (empty($values)) {
            $this->getQuery()->whereRaw('1 = 0');
            return;
        }

        $this->getQuery()->whereIn($this->localKey, $values);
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
            $dictionary[$result->getDataValue($this->localKey)] = $result;
        }

        foreach ($models as $model) {
            $key = $model->getDataValue($this->foreignKey);
            $model->setRelation($relation, $dictionary[$key] ?? null);
        }
    }

    /**
     * 存在性查询列
     * @param string $outerTable
     * @return array
     */
    protected function getExistenceColumns(string $outerTable): array
    {
        return [$this->getRelatedReference() . '.' . $this->localKey, $outerTable . '.' . $this->foreignKey];
    }

    /**
     * 获取关联数据
     * @return Model|null
     */
    public function getRelation(): ?Model
    {
        if ($this->getParentKeyValue() === null) {
            return null;
        }

        /** @var Model|null $model */
        $model = $this->query()->first();

        return $model;
    }

    /**
     * 关联模型挂载到父模型
     * @param Model|null $model
     * @return Model|null
     */
    public function associate(?Model $model): ?Model
    {
        $this->parent->setAttribute($this->foreignKey, $model?->getAttribute($this->localKey));

        return $model;
    }

    /**
     * 解除父模型的外键
     * @return BelongsTo
     */
    public function dissociate(): self
    {
        $this->parent->setAttribute($this->foreignKey, null);

        return $this;
    }
}
