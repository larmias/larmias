<?php

declare(strict_types=1);

namespace Larmias\Routing;

use Larmias\Contracts\ContainerInterface;
use Larmias\Routing\Contracts\RouterFactoryInterface;
use Larmias\Routing\Contracts\RouterInterface;

class RouterFactory implements RouterFactoryInterface
{
    public function __construct(protected ContainerInterface $container)
    {
    }

    public function make(): RouterInterface
    {
        return $this->container->make(Router::class, [], true);
    }
}