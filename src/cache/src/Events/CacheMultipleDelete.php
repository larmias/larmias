<?php

declare(strict_types=1);

namespace Larmias\Cache\Events;

class CacheMultipleDelete extends CacheEvent
{
    public function __construct(public string $driverName, public array $keys, public bool $success = true)
    {
    }
}