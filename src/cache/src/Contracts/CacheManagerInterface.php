<?php

declare(strict_types=1);

namespace Larmias\Cache\Contracts;

use Larmias\Contracts\CacheInterface;

interface CacheManagerInterface
{
    /**
     * @param string|null $name
     * @return CacheInterface
     */
    public function get(?string $name = null): CacheInterface;
}