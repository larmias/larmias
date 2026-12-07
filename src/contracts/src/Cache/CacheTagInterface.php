<?php

declare(strict_types=1);

namespace Larmias\Contracts\Cache;

interface CacheTagInterface
{
    public function tag(string|array $tags): CacheTagHandlerInterface;
}