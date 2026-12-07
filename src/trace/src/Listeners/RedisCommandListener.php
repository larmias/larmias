<?php

declare(strict_types=1);

namespace Larmias\Trace\Listeners;

use Larmias\Event\Contracts\ListenerInterface;
use Larmias\Redis\Events\CommandExecuted;
use Larmias\Trace\Contracts\TraceContextInterface;
use Larmias\Trace\Contracts\TraceInterface;

class RedisCommandListener implements ListenerInterface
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
            CommandExecuted::class,
        ];
    }

    /**
     * @param object $event
     * @return void
     */
    public function process(object $event): void
    {
        /** @var CommandExecuted $event */
        $collector = $this->traceContext->getTrace()->getCollector(TraceInterface::REDIS);
        $collector->afterHandle([
            'connection' => $event->connection,
            'command' => $event->command,
            'args' => $event->args,
        ]);
    }
}