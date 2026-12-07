<?php

declare(strict_types=1);

namespace Larmias\Cache\Contracts;

use Larmias\Contracts\CacheInterface;

interface CacheDriverInterface extends CacheInterface, CacheSetInterface
{
    /**
     * @param string $key
     * @param mixed|null $default
     * @return mixed
     */
    public function getConfig(string $key, mixed $default = null): mixed;
}