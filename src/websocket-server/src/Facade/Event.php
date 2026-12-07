<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Facade;

use Larmias\Facade\AbstractFacade;
use Larmias\WebSocketServer\Contracts\EventInterface;

/**
 * @method static EventInterface on(string $name, mixed $handler, string $nsp = '/')
 * @method static array namespaces()
 * @method static bool hasListen(string $name, string $nsp = '/')
 */
class Event extends AbstractFacade
{
    public static function getFacadeAccessor(): string|object
    {
        return EventInterface::class;
    }
}