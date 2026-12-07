<?php

declare(strict_types=1);

namespace Larmias\Cache\Events;

class CacheWrite extends CacheEvent
{
    public function __construct(public string $driverName, public string $key, public mixed $value, public ?int $second = null, public bool $success = true)
    {
    }
}