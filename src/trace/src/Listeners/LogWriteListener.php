<?php

declare(strict_types=1);

namespace Larmias\Trace\Listeners;

use Larmias\Event\Contracts\ListenerInterface;
use Larmias\Log\Events\LogWrite;
use Larmias\Trace\Contracts\TraceContextInterface;
use Larmias\Trace\Contracts\TraceInterface;

class LogWriteListener implements ListenerInterface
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
            LogWrite::class,
        ];
    }

    /**
     * @param object $event
     * @return void
     */
    public function process(object $event): void
    {
        /** @var LogWrite $event */
        $collector = $this->traceContext->getTrace()->getCollector(TraceInterface::LOG);
        $collector->afterHandle([
            'name' => $event->name,
            'logs' => $event->logs,
        ]);
    }
}