<?php

declare(strict_types=1);

namespace Larmias\Cache\Facade;

use Larmias\Contracts\Cache\CacheTagHandlerInterface;
use Larmias\Contracts\CacheInterface;
use Larmias\Facade\AbstractFacade;

/**
 * @method static CacheTagHandlerInterface tag(string|array $tags)
 * @method static mixed get(string $key, mixed $default = null)
 * @method static bool set(string $key, mixed $value, mixed $ttl = null)
 * @method static bool delete(string $key)
 * @method static bool clear()
 * @method static iterable getMultiple(array $keys, mixed $default = null)
 * @method static bool setMultiple(array $values, mixed $ttl = null)
 * @method static bool deleteMultiple(array $keys)
 * @method static bool has(string $key)
 * @method static int|null increment(string $key, int $step = 1)
 * @method static int|null decrement(string $key, int $step = 1)
 * @method static mixed remember(string $key, mixed $value, mixed $ttl = null)
 */
class Cache extends AbstractFacade
{
    public static function getFacadeAccessor(): string|object
    {
        return CacheInterface::class;
    }
}