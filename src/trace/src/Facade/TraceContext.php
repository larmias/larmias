<?php

declare(strict_types=1);

namespace Larmias\Trace\Facade;

use Larmias\Facade\AbstractFacade;
use Larmias\Trace\Contracts\CollectorInterface;
use Larmias\Trace\Contracts\TraceContextInterface;
use Larmias\Trace\Contracts\TraceInterface;

/**
 * @method static TraceInterface enabled(bool $enabled)
 * @method static TraceInterface getTrace(?int $cid = null)
 * @method static string|null getBatchId()
 * @method static TraceContextInterface setBatchId(?string $batchId = null)
 * @method static void output(?string $outputDefault = null)
 * @method static string getTitle()
 * @method static TraceContextInterface setTitle(?string $title = null)
 * @method static bool hasCollector(string $name)
 * @method static TraceContextInterface resetCollector(string $name)
 * @method static TraceContextInterface resetAllCollector()
 * @method static CollectorInterface getCollector(string $name)
 * @method static CollectorInterface[] getAllCollector()
 */
class TraceContext extends AbstractFacade
{
    /**
     * @return string|object
     */
    public static function getFacadeAccessor(): string|object
    {
        return TraceContextInterface::class;
    }
}