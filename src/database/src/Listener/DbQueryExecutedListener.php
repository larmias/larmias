<?php

declare(strict_types=1);

namespace Larmias\Database\Listener;

use Larmias\Contracts\StdoutLoggerInterface;
use Larmias\Database\Events\QueryExecuted;
use Larmias\Event\Contracts\ListenerInterface;

class DbQueryExecutedListener implements ListenerInterface
{
    public function __construct(protected StdoutLoggerInterface $logger)
    {
    }

    /**
     * @return string[]
     */
    public function listen(): array
    {
        return [
            QueryExecuted::class,
        ];
    }

    public function process(object $event): void
    {
        /** @var QueryExecuted $event */
        $sql = $event->sql;
        $sql = $event->connection->buildSql($sql, $event->bindings);
        $this->logger->sql($sql);
    }
}
