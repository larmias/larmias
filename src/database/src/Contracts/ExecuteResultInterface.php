<?php

declare(strict_types=1);

namespace Larmias\Database\Contracts;

interface ExecuteResultInterface
{
    /**
     * 获取执行sql.
     */
    public function getExecuteSql(): string;

    /**
     * 获取执行绑定参数.
     * @return array<mixed>
     */
    public function getExecuteBindings(): array;

    /**
     * 获取执行时间.
     */
    public function getExecuteTime(): float;

    /**
     * 获取影响行数.
     */
    public function getRowCount(): int;

    /**
     * 获取查询结果集.
     * @return array<mixed>
     */
    public function getResultSet(): array;

    /**
     * 获取新增插入的ID.
     */
    public function getInsertId(): ?string;
}
