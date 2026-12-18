<?php

declare(strict_types=1);

namespace Larmias\Database\Model;

use Larmias\Collection\Collection as BaseCollection;
use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CollectionInterface;

class Collection extends BaseCollection implements CollectionInterface
{
    /**
     * 批量更新数据.
     * @param array<mixed> $data
     */
    public function update(array $data = []): bool
    {
        $this->each(fn (Model $model) => $model->save($data));
        return true;
    }

    /**
     * 批量删除数据.
     */
    public function delete(): bool
    {
        $this->each(fn (Model $model) => $model->delete());
        return true;
    }

    /**
     * 批量设置隐藏的属性.
     * @param array<mixed> $hidden
     */
    public function hidden(array $hidden = [], bool $merge = false): self
    {
        $this->each(fn (Model $model) => $model->hidden($hidden, $merge));
        return $this;
    }

    /**
     * 批量设置输出的属性.
     * @param array<mixed> $visible
     */
    public function visible(array $visible = [], bool $merge = false): self
    {
        $this->each(fn (Model $model) => $model->visible($visible, $merge));
        return $this;
    }

    /**
     * 批量设置追加的属性.
     * @param array<mixed> $append
     */
    public function append(array $append = [], bool $merge = false): self
    {
        $this->each(fn (Model $model) => $model->append($append, $merge));
        return $this;
    }

    /**
     * 批量设置属性映射.
     * @param array<mixed> $mapping
     */
    public function mapping(array $mapping = []): self
    {
        $this->each(fn (Model $model) => $model->mapping($mapping));
        return $this;
    }

    /**
     * 批量设置属性命名转换.
     */
    public function convertNameType(?int $convertNameType = null): self
    {
        $this->each(fn (Model $model) => $model->convertNameType($convertNameType));
        return $this;
    }
}
