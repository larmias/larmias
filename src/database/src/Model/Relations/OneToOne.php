<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Larmias\Database\Model;

/**
 * 一对一关联（父模型持有关联键）
 */
abstract class OneToOne extends Relation
{
    /**
     * 获取父模型关联键值
     * @return mixed
     */
    public function getParentKeyValue(): mixed
    {
        return $this->parent->getDataValue($this->localKey);
    }
}
