<?php

declare(strict_types=1);

namespace Larmias\Routing\Exceptions;

class RouteNotFoundException extends RouteException
{
    public function __construct(string $path = '')
    {
        parent::__construct('Route Not Found ' . $path,404);
    }
}