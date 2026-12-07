<?php

declare(strict_types=1);

namespace Larmias\Cache\Events;

class CacheRead extends CacheEvent
{
    public function __construct(public string $driverName, public string $key, public mixed $value = null, public bool $success = true)
    {
    }
}