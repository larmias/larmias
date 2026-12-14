<?php

declare(strict_types=1);

namespace Larmias\Coroutine;

use Larmias\Contracts\Sync\LockerInterface;
use Larmias\Facade\AbstractFacade;

/**
 * @method static bool lock(string $key = null)
 * @method static bool unlock(string $key = null)
 */
class Locker extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return LockerInterface::class;
    }
}
