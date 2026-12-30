<?php

declare(strict_types=1);

namespace Larmias\Coroutine;

use Larmias\Contracts\Coroutine\CoroutineCallableInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Facade\AbstractFacade;

/**
 * @method static CoroutineCallableInterface create(callable $callable, ...$params)
 * @method static int id()
 * @method static int pid(?int $id = null)
 * @method static void set(array $config)
 * @method static void defer(callable $callable)
 * @method static mixed yield (mixed $value = null)
 * @method static mixed resume(int $id, mixed ...$params)
 * @method static bool isCoroutine()
 * @method static bool isFiber()
 * @method static bool isTrueAsync()
 */
class Coroutine extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return CoroutineInterface::class;
    }
}
