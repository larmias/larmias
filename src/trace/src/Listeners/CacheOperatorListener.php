<?php

declare(strict_types=1);

namespace Larmias\Trace\Listeners;

use Larmias\Cache\Events\CacheClear;
use Larmias\Cache\Events\CacheDelete;
use Larmias\Cache\Events\CacheHas;
use Larmias\Cache\Events\CacheMultipleDelete;
use Larmias\Cache\Events\CacheMultipleRead;
use Larmias\Cache\Events\CacheMultipleWrite;
use Larmias\Cache\Events\CacheRead;
use Larmias\Cache\Events\CacheWrite;
use Larmias\Event\Contracts\ListenerInterface;
use Larmias\Trace\Contracts\TraceContextInterface;
use Larmias\Trace\Contracts\TraceInterface;

class CacheOperatorListener implements ListenerInterface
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
            CacheRead::class,
            CacheWrite::class,
            CacheHas::class,
            CacheDelete::class,
            CacheClear::class,
            CacheMultipleRead::class,
            CacheMultipleWrite::class,
            CacheMultipleDelete::class,
        ];
    }

    /**
     * @param object $event
     * @return void
     */
    public function process(object $event): void
    {
        $collector = $this->traceContext->getTrace()->getCollector(TraceInterface::CACHE);
        $collector->afterHandle(['event' => $event]);
    }
}