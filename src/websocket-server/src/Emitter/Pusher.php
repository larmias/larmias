<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Emitter;

use Larmias\WebSocketServer\Contracts\ConnectionManagerInterface;
use Larmias\WebSocketServer\Contracts\EncoderInterface;
use Larmias\WebSocketServer\Contracts\PusherInterface;
use Larmias\WebSocketServer\Contracts\RoomInterface;
use Larmias\WebSocketServer\Contracts\SidProviderInterface;
use Larmias\WebSocketServer\Message\Event as EventMessage;
use Throwable;

use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function in_array;
use function is_array;
use function is_int;
use function is_string;

class Pusher implements PusherInterface
{
    protected array $to = [];

    protected array $rooms = [];

    protected array $except = [];

    public function __construct(
        protected ConnectionManagerInterface $connectionManager,
        protected EncoderInterface $encoder,
        protected SidProviderInterface $sidProvider,
        protected ?RoomInterface $room = null,
        protected string $nsp = '/',
    ) {
    }

    /**
     * 给sid或房间发送数据（优先按房间解析，回退本地精确sid）.
     */
    public function to(...$values): PusherInterface
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                $this->to(...$value);
                continue;
            }
            if (! is_string($value) && ! is_int($value)) {
                continue;
            }
            $value = (string) $value;
            if ($value === '' || in_array($value, $this->to, true)) {
                continue;
            }
            $this->to[] = $value;
        }

        return $this;
    }

    /**
     * 仅给房间内的sid发送数据.
     */
    public function in(...$values): PusherInterface
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                $this->in(...$value);
                continue;
            }
            if (! is_string($value) && ! is_int($value)) {
                continue;
            }
            $value = (string) $value;
            if ($value === '' || in_array($value, $this->rooms, true)) {
                continue;
            }
            $this->rooms[] = $value;
        }

        return $this;
    }

    /**
     * 排除指定的sid.
     */
    public function except(...$values): PusherInterface
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                $this->except(...$value);
                continue;
            }
            if (! is_string($value) && ! is_int($value)) {
                continue;
            }
            $value = (string) $value;
            if ($value === '' || in_array($value, $this->except, true)) {
                continue;
            }
            $this->except[] = $value;
        }

        return $this;
    }

    /**
     * 推送事件消息.
     */
    public function emit(string $event, ...$data): void
    {
        $this->push(new EventMessage($event, $data, $this->nsp));
    }

    /**
     * 发送数据.
     */
    public function push(mixed $data): void
    {
        $sids = [];
        foreach ($this->rooms as $room) {
            if ($this->room === null) {
                break;
            }
            $clients = $this->room->getClients($room);
            if (! empty($clients)) {
                $sids = array_merge($sids, $clients);
            }
        }

        foreach ($this->to as $target) {
            $clients = $this->room ? $this->room->getClients($target) : [];
            if (! empty($clients)) {
                $sids = array_merge($sids, $clients);
            } elseif ($target !== '') {
                $sids[] = $target;
            }
        }

        $sids = array_values(array_unique(array_map(static fn ($sid): string => (string) $sid, $sids)));
        foreach ($sids as $sid) {
            if (in_array($sid, $this->except, true)) {
                continue;
            }
            $this->sendMessage($sid, $data);
        }
    }

    /**
     * 给指定连接发送数据.
     */
    public function sendMessage(string $sid, mixed $data): void
    {
        $id = $this->resolveLocalId($sid);
        if ($id === null) {
            return;
        }
        $connection = $this->connectionManager->get($id);
        if ($connection === null) {
            return;
        }
        $connection->send($this->encoder->encode($data));
    }

    /**
     * 校验并解析为本地连接ID.
     */
    protected function resolveLocalId(string $sid): ?int
    {
        if ($sid === '' || ! $this->sidProvider->isLocal()) {
            return null;
        }

        try {
            $id = $this->sidProvider->getId($sid);
            if ($this->sidProvider->getSid($id) !== $sid) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        return $this->connectionManager->exists($id) ? $id : null;
    }
}
