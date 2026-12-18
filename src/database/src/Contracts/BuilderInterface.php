<?php

declare(strict_types=1);

namespace Larmias\Database\Contracts;

interface BuilderInterface
{
    /**
     * 查询.
     * @param array<mixed> $options
     */
    public function select(array $options): SqlPrepareInterface;

    /**
     * 新增.
     * @param array<mixed> $options
     */
    public function insert(array $options): SqlPrepareInterface;

    /**
     * 批量新增.
     * @param array<mixed> $options
     */
    public function insertAll(array $options): SqlPrepareInterface;

    /**
     * 修改.
     * @param array<mixed> $options
     */
    public function update(array $options): SqlPrepareInterface;

    /**
     * 删除.
     * @param array<mixed> $options
     */
    public function delete(array $options): SqlPrepareInterface;

    /**
     * 聚合查询.
     */
    public function aggregate(string $type, string $field, string $name): string;
}
