<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Larmias\Database\Model;

/**
 * 多态一对多
 *
 * 例：Post morphMany Comment（commentable_id + commentable_type）
 */
class MorphMany extends HasMany
{
    /**
     * @param Model $parent
     * @param string $modelClass
     * @param string $morphTypeField
     * @param string $morphClass
     * @param string $foreignKey
     * @param string $localKey
     */
    public function __construct(
        Model $parent,
        string $modelClass,
        protected string $morphTypeField,
        protected string $morphClass,
        string $foreignKey,
        string $localKey
    ) {
        parent::__construct($parent, $modelClass, $foreignKey, $localKey);
    }

    protected function setForeignAttributes(Model $model): void
    {
        parent::setForeignAttributes($model);
        $model->setAttribute($this->morphTypeField, $this->morphClass);
    }

    /**
     * 附加类型约束
     * @return void
     */
    protected function initQuery(): void
    {
        $this->query->where($this->morphTypeField, $this->morphClass);
    }
}
