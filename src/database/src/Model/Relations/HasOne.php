<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CollectionInterface;

class HasOne extends OneToOne
{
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

        $this->query->where($this->foreignKey, $value);
    }

    /**
     * 预载入约束
     * @param CollectionInterface $models
     * @return void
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
            $dictionary[$result->getDataValue($this->foreignKey)] = $result;
        }

        foreach ($models as $model) {
            $key = $model->getDataValue($this->localKey);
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
        return [$this->getRelatedReference() . '.' . $this->foreignKey, $outerTable . '.' . $this->localKey];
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
     * 保存关联数据
     * @param array $data
     * @return Model|null
     */
    public function save(array $data = []): ?Model
    {
        $model = $this->newModel($data);
        $this->setForeignAttributes($model);

        return $model->save() ? $model : null;
    }

    /**
     * 创建关联数据
     * @param array $data
     * @return Model|null
     */
    public function create(array $data = []): ?Model
    {
        return $this->save($data);
    }
}
