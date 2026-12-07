<?php

declare(strict_types=1);

namespace Larmias\Cache\Events;

class CacheDelete extends CacheEvent
{
    public function __construct(public string $driverName, public string $key, public bool $success = true)
    {
    }
}