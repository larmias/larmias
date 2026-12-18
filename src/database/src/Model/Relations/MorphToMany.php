<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Larmias\Database\Model;

/**
 * 多态多对多.
 *
 * 例：Post morphToMany Tag（taggables: taggable_id + taggable_type + tag_id）
 */
class MorphToMany extends BelongsToMany
{
    public function __construct(
        Model $parent,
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
     */
    protected function initQuery(): void
    {
        parent::initQuery();

        $this->query->where($this->pivotAlias . '.' . $this->morphTypeField, $this->morphClass);
    }

    /**
     * 中间表固定查询条件.
     * @return array<mixed>
     */
    protected function pivotConditions(): array
    {
        return [$this->morphTypeField => $this->morphClass];
    }

    /**
     * 中间表固定写入字段.
     * @return array<mixed>
     */
    protected function pivotValues(): array
    {
        return [$this->morphTypeField => $this->morphClass];
    }
}
