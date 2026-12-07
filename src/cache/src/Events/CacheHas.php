<?php

declare(strict_types=1);

namespace Larmias\Cache\Events;

class CacheHas extends CacheEvent
{
    public function __construct(public string $driverName, public string $key, public bool $success = true)
    {
    }
}