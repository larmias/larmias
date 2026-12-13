<?php

declare(strict_types=1);

namespace Larmias\Database\Contracts;

interface SequenceInterface
{
    /**
     * 显式写入自增主键后同步序列，使序列不会再生成已有的值
     * @param string $table
     * @param string $column
     * @return void
     */
    public function syncSequence(string $table, string $column): void;
}
