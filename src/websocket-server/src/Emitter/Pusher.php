<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Emitter;

use Larmias\WebSocketServer\Contracts\ConnectionManagerInterface;
use Larmias\WebSocketServer\Contracts\EncoderInterface;
use Larmias\WebSocketServer\Contracts\PusherInterface;
use Larmias\WebSocketServer\Contracts\RoomInterface;
use Larmias\WebSocketServer\Contracts\SidProviderInterface;
use Larmias\WebSocketServer\Message\Event as EventMessage;
use function in_array;
use function array_unique;

class Pusher implements PusherInterface
{
    /**
     * @var array
     */
    protected array $to = [];


    protected array $except = [];

    public function __construct(
        protected ConnectionManagerInterface $connectionManager,
        protected EncoderInterface           $encoder,
        protected SidProviderInterface       $sidProvider,
        protected ?RoomInterface             $room = null,
    )
    {
    }

    /**
     * 给sid发送数据
     * @param ...$values
     * @return PusherInterface
     */
    public function to(...$values): PusherInterface
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                $this->to(...$value);
            } elseif (!in_array($value, $this->to)) {
                $this->to[] = $value;
            }
        }

        return $this;
    }

    /**
     * 给房间内的sid发送数据
     * @param ...$values
     * @return PusherInterface
     */
    public function in(...$values): PusherInterface
    {
        return $this->to(...$values);
    }

    /**
     * 排除指定的sid
     * @param ...$values
     * @return PusherInterface
     */
    public function except(...$values): PusherInterface
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                $this->except(...$value);
            } elseif (!in_array($value, $this->except)) {
                $this->except[] = $value;
            }
        }

        return $this;
    }

    /**
     * 推送事件消息
     * @param string $event
     * @param ...$data
     * @return void
     */
    public function emit(string $event, ...$data): void
    {
        $this->push(new EventMessage($event, $data));
    }

    /**
     * 发送数据
     * @param mixed $data
     * @return void
     */
    public function push(mixed $data): void
    {
        $sids = [];
        foreach ($this->to as $item) {
            $clients = $this->room ? $this->room->getClients((string)$item) : [];
            if (!empty($clients)) {
                $sids = array_merge($sids, $clients);
            } else {
                $sids[] = $item;
            }
        }

        $sids = array_unique($sids);
        foreach ($sids as $sid) {
            if (in_array($sid, $this->except)) {
                continue;
            }
            $this->sendMessage($sid, $data);
        }
    }

    /**
     * 给指定连接发送数据
     * @param string $sid
     * @param mixed $data
     * @return void
     */
    public function sendMessage(string $sid, mixed $data): void
    {
        $id = $this->sidProvider->getId($sid);
        $connection = $this->connectionManager->get($id);
        $connection?->send($this->encoder->encode($data));
    }
}