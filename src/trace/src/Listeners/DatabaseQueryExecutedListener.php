<?php

declare(strict_types=1);

namespace Larmias\Trace\Listeners;

use Larmias\Event\Contracts\ListenerInterface;
use Larmias\Database\Events\QueryExecuted;
use Larmias\Trace\Contracts\TraceContextInterface;
use Larmias\Trace\Contracts\TraceInterface;

class DatabaseQueryExecutedListener implements ListenerInterface
{
    /**
     * @param TraceContextInterface $traceContext
     */
    public function __construct(protected TraceContextInterface $traceContext)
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

    /**
     * @param object $event
     * @return void
     */
    public function process(object $event): void
    {
        /** @var QueryExecuted $event */
        $collector = $this->traceContext->getTrace()->getCollector(TraceInterface::SQL);
        $collector->afterHandle([
            'sql' => $event->connection->buildSql($event->sql, $event->bindings),
            'time' => $event->time,
        ]);
    }
}