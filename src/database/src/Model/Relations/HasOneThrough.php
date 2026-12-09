<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Larmias\Database\Model;

class HasOneThrough extends HasManyThrough
{
    /**
     * 是否是一对一
     * @return bool
     */
    protected function isOne(): bool
    {
        return true;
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
}
