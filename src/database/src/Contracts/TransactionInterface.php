<?php

declare(strict_types=1);

namespace Larmias\Database\Contracts;

interface TransactionInterface
{
    /**
     * 开启事务
     */
    public function beginTransaction(): void;

    /**
     * 事务提交.
     */
    public function commit(): void;

    /**
     * 事务回滚.
     */
    public function rollback(): void;
}
