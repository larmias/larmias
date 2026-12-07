<?php

declare(strict_types=1);

namespace Larmias\Cache\Contracts;

interface CacheSetInterface
{
    public function sAdd(string $key, mixed $value): int;

    public function sDel(string $key): bool;

    public function sMembers(string $key): array;
}