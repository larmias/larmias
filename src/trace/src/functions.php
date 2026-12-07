<?php

declare(strict_types=1);

namespace Larmias\Trace;

use Larmias\Context\ApplicationContext;
use Larmias\Trace\Contracts\CollectorInterface;
use Larmias\Trace\Contracts\TraceContextInterface;
use Larmias\Trace\Contracts\TraceInterface;
use Throwable;

/**
 * @param mixed $message
 * @return void
 * @throws Throwable
 */
function trace(mixed $message): void
{
    $traceContext = ApplicationContext::getContainer()->get(TraceContextInterface::class);
    /** @var CollectorInterface $collector */
    $collector = $traceContext->getTrace()->getCollector(TraceInterface::DEBUG);
    $collector->afterHandle(['message' => $message]);
}
