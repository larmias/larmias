<?php

declare(strict_types=1);

namespace Larmias\Engine;

use Larmias\Contracts\SignalHandlerInterface;
use Larmias\Facade\AbstractFacade;

/**
 * @method static bool onSignal($signal, callable $func)
 * @method static bool offSignal($signal)
 */
class SignalHandler extends AbstractFacade
{
    public static function getFacadeAccessor(): string|object
    {
        return SignalHandlerInterface::class;
    }
}