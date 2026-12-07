<?php

declare(strict_types=1);

namespace Larmias\Cache\Events;

class CacheClear extends CacheEvent
{
    public function __construct(public string $driverName, public bool $success = true)
    {
    }
}