<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Room;

use Larmias\WebSocketServer\Contracts\RoomInterface;

use function array_diff;
use function array_values;
use function in_array;
use function is_string;

class Memory implements RoomInterface
{
    protected array $rooms = [];

    /**
     * 加入房间.
     */
    public function join(string $id, array|string $rooms): void
    {
        $rooms = is_string($rooms) ? [$rooms] : $rooms;
        foreach ($rooms as $room) {
            $room = (string) $room;
            if (! isset($this->rooms[$room])) {
                $this->rooms[$room] = [];
            }

            if (in_array($id, $this->rooms[$room], true)) {
                continue;
            }

            $this->rooms[$room][] = $id;
        }
    }

    /**
     * 离开房间.
     */
    public function leave(string $id, array|string $rooms): void
    {
        $rooms = is_string($rooms) ? [$rooms] : $rooms;
        foreach ($rooms as $room) {
            $room = (string) $room;
            if (empty($this->rooms[$room])) {
                unset($this->rooms[$room]);
                continue;
            }

            if (! in_array($id, $this->rooms[$room], true)) {
                continue;
            }

            $members = array_values(array_diff($this->rooms[$room], [$id]));
            if ($members === []) {
                unset($this->rooms[$room]);
                continue;
            }

            $this->rooms[$room] = $members;
        }
    }

    /**
     * 获取房间客户列表.
     */
    public function getClients(string $room): array
    {
        return $this->rooms[$room] ?? [];
    }
}
