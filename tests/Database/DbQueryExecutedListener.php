<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Database\Events\QueryExecuted;
use Larmias\Event\Contracts\ListenerInterface;

class DbQueryExecutedListener implements ListenerInterface
{
    /**
     * 执行过的 SQL，供断言使用
     * @var array<int, string>
     */
    public static array $sql = [];

    public function listen(): array
    {
        return [
            QueryExecuted::class,
        ];
    }

    public function process(object $event): void
    {
        /** @var QueryExecuted $event */
        self::$sql[] = $event->sql;
        \Larmias\Support\println();
        \Larmias\Support\println($event->connection->buildSql($event->sql, $event->bindings));
    }
}