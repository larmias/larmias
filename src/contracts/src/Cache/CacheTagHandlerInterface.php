<?php

declare(strict_types=1);

namespace Larmias\Contracts\Cache;

interface CacheTagHandlerInterface
{
    public function set(string $key, mixed $value, mixed $ttl = null): bool;

    public function remember(string $key, mixed $value, mixed $ttl = null): mixed;

    public function clear(): bool;

    public function items(string|array $tag): array;
}