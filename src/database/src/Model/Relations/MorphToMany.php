<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

/**
 * 多态多对多
 *
 * 例：Post morphToMany Tag（taggables: taggable_id + taggable_type + tag_id）
 */
class MorphToMany extends BelongsToMany
{
    /**
     * @param \Larmias\Database\Model $parent
     * @param string $modelClass
     * @param string $middleClass
     * @param string $foreignKey
     * @param string $localKey
     * @param string $morphTypeField
     * @param string $morphClass
     */
    public function __construct(
        \Larmias\Database\Model $parent,
        string $modelClass,
        string $middleClass,
        string $foreignKey,
        string $localKey,
        protected string $morphTypeField,
        protected string $morphClass
    ) {
        parent::__construct($parent, $modelClass, $middleClass, $foreignKey, $localKey);
    }

    /**
     * 附加类型约束
     * @return void
     */
    protected function initQuery(): void
    {
        parent::initQuery();

        $this->query->where($this->pivotAlias . '.' . $this->morphTypeField, $this->morphClass);
    }

    /**
     * 中间表固定查询条件
     * @return array
     */
    protected function pivotConditions(): array
    {
        return [$this->morphTypeField => $this->morphClass];
    }

    /**
     * 中间表固定写入字段
     * @return array
     */
    protected function pivotValues(): array
    {
        return [$this->morphTypeField => $this->morphClass];
    }
}
