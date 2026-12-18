<?php

declare(strict_types=1);

namespace Larmias\Database\Query\Concerns;

use Closure;
use Larmias\Database\Query\BaseQuery;

/**
 * @mixin BaseQuery
 */
trait Transaction
{
    /**
     * 开启事务
     */
    public function beginTransaction(): void
    {
        $this->getConnection()->beginTransaction();
    }

    /**
     * 事务提交.
     */
    public function commit(): void
    {
        $this->getConnection()->commit();
    }

    /**
     * 事务回滚.
     */
    public function rollback(): void
    {
        $this->getConnection()->rollback();
    }

    /**
     * 事务处理回调.
     */
    public function transaction(Closure $callback): mixed
    {
        return $this->getConnection()->transaction($callback);
    }
}
