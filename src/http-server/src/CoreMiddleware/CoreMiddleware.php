<?php

declare(strict_types=1);

namespace Larmias\HttpServer\CoreMiddleware;

use Larmias\Contracts\ContextInterface;
use Larmias\Middleware\CoreMiddleware as BaseCoreMiddleware;
use Closure;
use Throwable;

class CoreMiddleware extends BaseCoreMiddleware
{
    /**
     * @param Closure $handler
     * @return RequestHandler
     * @throws Throwable
     */
    public function wrapHandler(Closure $handler): RequestHandler
    {
        return new RequestHandler($this->container->get(ContextInterface::class), $handler);
    }
}