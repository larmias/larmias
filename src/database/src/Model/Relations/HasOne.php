<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CollectionInterface;

class HasOne extends OneToOne
{
    /**
     * 预载入约束
     */
    public function addEagerConstraints(CollectionInterface $models): void
    {
        $values = $this->collectKeyValues($models, $this->localKey);

        if (empty($values)) {
            $this->getQuery()->whereRaw('1 = 0');
            return;
        }

        $this->getQuery()->whereIn($this->foreignKey, $values);
    }

    /**
     * 回填预载入结果.
     * @param array<mixed> $models
     */
    public function match(array $models, CollectionInterface $results, string $relation): void
    {
        $dictionary = [];

        foreach ($results as $result) {
            $dictionary[$result->getDataValue($this->foreignKey)] = $result;
        }

        foreach ($models as $model) {
            $key = $model->getDataValue($this->localKey);
            $model->setRelation($relation, $dictionary[$key] ?? null);
        }
    }

    /**
     * 获取关联数据.
     */
    public function getRelation(): ?Model
    {
        if ($this->getParentKeyValue() === null) {
            return null;
        }

        /* @var null|Model $model */
        return $this->query()->first();
    }

    /**
     * 保存关联数据.
     * @param array<mixed> $data
     */
    public function save(array $data = []): ?Model
    {
        $model = $this->newModel($data);
        $this->setForeignAttributes($model);

        return $model->save() ? $model : null;
    }

    /**
     * 创建关联数据.
     * @param array<mixed> $data
     */
    public function create(array $data = []): ?Model
    {
        return $this->save($data);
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

        $this->query->where($this->foreignKey, $value);
    }

    /**
     * 存在性查询列.
     * @return array<mixed>
     */
    protected function getExistenceColumns(string $outerTable): array
    {
        return [$this->getRelatedReference() . '.' . $this->foreignKey, $outerTable . '.' . $this->localKey];
    }
}
