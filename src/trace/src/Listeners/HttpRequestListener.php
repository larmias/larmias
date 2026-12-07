<?php

declare(strict_types=1);

namespace Larmias\Trace\Listeners;

use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Event\Contracts\ListenerInterface;
use Larmias\HttpServer\Events\HttpRequestStart;
use Larmias\HttpServer\Events\HttpRequestEnd;
use Larmias\Trace\Contracts\TraceContextInterface;
use Larmias\Trace\Contracts\TraceInterface;
use Throwable;
use function Larmias\Support\format_exception;

class HttpRequestListener implements ListenerInterface
{
    /**
     * @param TraceContextInterface $traceContext
     * @param ContextInterface $context
     * @param CoroutineInterface|null $coroutine
     */
    public function __construct(protected TraceContextInterface $traceContext, protected ContextInterface $context, protected ?CoroutineInterface $coroutine = null)
    {
    }

    /**
     * @return string[]
     */
    public function listen(): array
    {
        return [
            HttpRequestStart::class,
            HttpRequestEnd::class,
        ];
    }

    /**
     * @param object $event
     * @return void
     */
    public function process(object $event): void
    {
        $trace = $this->traceContext->getTrace();
        $httpCollector = $trace->getCollector(TraceInterface::HTTP);
        $isOutput = false;

        if ($event instanceof HttpRequestStart) {
            $httpCollector->beforeHandle(['request' => $event->request]);
        } else if ($event instanceof HttpRequestEnd) {
            $httpCollector->afterHandle(['request' => $event->request, 'response' => $event->response]);
            $isOutput = $event->request->getMethod() !== 'OPTIONS';
            if ($event->throwable) {
                $trace->getCollector(TraceInterface::EXCEPT)->afterHandle(['exception' => $event->throwable]);
            }
        }

        if ($isOutput) {
            try {
                $trace->output();
            } catch (Throwable $e) {
                \Larmias\Support\println(format_exception($e));
            }
        }
    }
}