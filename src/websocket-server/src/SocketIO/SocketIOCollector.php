<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\SocketIO;

use Larmias\Contracts\ContainerInterface;
use Larmias\WebSocketServer\Contracts\RoomInterface;

class SocketIOCollector
{
    protected static ContainerInterface $container;

    /**
     * @var RoomInterface[]
     */
    protected static array $rooms = [];

    public static function init(ContainerInterface $container): void
    {
        static::$container = $container;
    }

    public static function join(string $nsp, string $sid): void
    {
        static::getRoom($nsp)->join($sid, $sid);
    }

    public static function leave(string $nsp, string $sid): void
    {
        static::getRoom($nsp)->leave($sid, $sid);
    }

    public static function getRoom(string $nsp): RoomInterface
    {
        if (!isset(static::$rooms[$nsp])) {
            static::$rooms[$nsp] = static::$container->make(RoomInterface::class, [], true);
        }

        return static::$rooms[$nsp];
    }
}