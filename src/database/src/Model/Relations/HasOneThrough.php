<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Larmias\Database\Model;

class HasOneThrough extends HasManyThrough
{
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
     * 是否是一对一
     */
    protected function isOne(): bool
    {
        return true;
    }
}
