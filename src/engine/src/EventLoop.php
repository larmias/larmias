<?php

declare(strict_types=1);

namespace Larmias\Engine;

use Larmias\Contracts\EventLoopInterface;
use Larmias\Facade\AbstractFacade;

/**
 * @method static bool onReadable($stream, callable $func, array $args = [])
 * @method static bool offReadable($stream)
 * @method static bool onWritable($stream, callable $func, array $args = [])
 * @method static bool offWritable($stream)
 * @method static void run()
 * @method static void stop()
 */
class EventLoop extends AbstractFacade
{
    public static function getFacadeAccessor(): string|object
    {
        return EventLoopInterface::class;
    }
}