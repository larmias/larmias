<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\SocketIO;

use Larmias\Contracts\ContainerInterface;
use Larmias\WebSocketServer\Contracts\RoomInterface;

use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function is_int;
use function is_string;

class SocketIOCollector
{
    protected static ContainerInterface $container;

    /**
     * @var RoomInterface[]
     */
    protected static array $rooms = [];

    /**
     * 按命名空间+连接记录业务房间.
     * @var array<string, array<string, array<string, bool>>>
     */
    protected static array $members = [];

    public static function init(ContainerInterface $container): void
    {
        static::$container = $container;
    }

    public static function reset(): void
    {
        static::$rooms = [];
        static::$members = [];
    }

    public static function join(string $nsp, string $sid): void
    {
        static::getRoom($nsp)->join($sid, $sid);
    }

    public static function leave(string $nsp, string $sid): void
    {
        $rooms = array_keys(static::$members[$nsp][$sid] ?? []);
        $rooms[] = $sid;
        $rooms = array_values(array_unique(array_map(static fn ($room): string => (string) $room, $rooms)));
        static::getRoom($nsp)->leave($sid, $rooms);
        unset(static::$members[$nsp][$sid]);
        if (empty(static::$members[$nsp])) {
            unset(static::$members[$nsp]);
        }
    }

    public static function trackJoin(string $nsp, string $sid, array|string $rooms): void
    {
        foreach (static::normalizeRooms($rooms) as $room) {
            if ($room === '') {
                continue;
            }
            static::$members[$nsp][$sid][$room] = true;
        }
    }

    public static function trackLeave(string $nsp, string $sid, array|string $rooms): void
    {
        foreach (static::normalizeRooms($rooms) as $room) {
            unset(static::$members[$nsp][$sid][$room]);
        }
        if (empty(static::$members[$nsp][$sid])) {
            unset(static::$members[$nsp][$sid]);
        }
        if (empty(static::$members[$nsp])) {
            unset(static::$members[$nsp]);
        }
    }

    public static function getRoom(string $nsp): RoomInterface
    {
        $nsp = $nsp === '' ? '/' : $nsp;
        if (! isset(static::$rooms[$nsp])) {
            static::$rooms[$nsp] = static::$container->make(RoomInterface::class, ['nsp' => $nsp], true);
        }

        return static::$rooms[$nsp];
    }

    /**
     * @return array<int, string>
     */
    protected static function normalizeRooms(array|string $rooms): array
    {
        $list = is_string($rooms) ? [$rooms] : $rooms;
        $result = [];
        foreach ($list as $room) {
            if (is_int($room) || is_string($room)) {
                $result[] = (string) $room;
            }
        }

        return array_values(array_unique($result));
    }
}
