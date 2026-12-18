<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Contracts;

use Larmias\Contracts\CollectionInterface as BaseCollectionInterface;

interface CollectionInterface extends BaseCollectionInterface
{
    /**
     * 批量更新数据.
     * @param array<mixed> $data
     */
    public function update(array $data = []): bool;

    /**
     * 批量删除数据.
     */
    public function delete(): bool;

    /**
     * 批量设置隐藏的属性.
     * @param array<mixed> $hidden
     */
    public function hidden(array $hidden = [], bool $merge = false): self;

    /**
     * 批量设置输出的属性.
     * @param array<mixed> $visible
     */
    public function visible(array $visible = [], bool $merge = false): self;

    /**
     * 批量设置追加的属性.
     * @param array<mixed> $append
     */
    public function append(array $append = [], bool $merge = false): self;

    /**
     * 批量设置属性映射.
     * @param array<mixed> $mapping
     */
    public function mapping(array $mapping = []): self;

    /**
     * 批量设置属性命名转换.
     */
    public function convertNameType(?int $convertNameType = null): self;
}
