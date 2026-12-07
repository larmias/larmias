<?php

declare(strict_types=1);

namespace Larmias\Cache\Events;

class CacheMultipleRead extends CacheEvent
{
    public function __construct(public string $driverName, public array $keys, public array $values = [], public array $valuesOfSuccess = [])
    {
    }
}