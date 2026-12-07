<?php

declare(strict_types=1);

namespace Larmias\Routing\Contracts;

interface RouterFactoryInterface
{
    /**
     * @return RouterInterface
     */
    public function make(): RouterInterface;
}