<?php

declare(strict_types=1);

namespace Larmias\Cache\Events;

class CacheMultipleWrite extends CacheEvent
{
    public function __construct(public string $driverName, public array $values = [], public ?int $seconds = null, public bool $success = true)
    {
    }
}