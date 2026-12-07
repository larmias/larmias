<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Emitter;

use Larmias\Contracts\ContainerInterface;
use Larmias\WebSocketServer\Contracts\PusherInterface;
use Larmias\WebSocketServer\Contracts\RoomInterface;
use Larmias\WebSocketServer\Contracts\SidProviderInterface;

trait Emitter
{
    protected int $id = -1;

    protected ContainerInterface $container;

    protected SidProviderInterface $sidProvider;

    protected RoomInterface $room;

    /**
     * 给sid发送数据
     * @param ...$values
     * @return PusherInterface
     */
    public function to(...$values): PusherInterface
    {
        return $this->makePusher()->to(...$values)->except($this->getSid());
    }

    /**
     * 给房间内的sid发送数据
     * @param ...$values
     * @return PusherInterface
     */
    public function in(...$values): PusherInterface
    {
        return $this->makePusher()->in(...$values);
    }

    /**
     * 发送事件消息
     * @param string $event
     * @param ...$data
     * @return void
     */
    public function emit(string $event, ...$data): void
    {
        $this->makePusher()->to($this->getSid())->emit($event, ...$data);
    }

    /**
     * @return PusherInterface
     */
    protected function makePusher(): PusherInterface
    {
        /** @var PusherInterface $pusher */
        $pusher = $this->container->make(PusherInterface::class, ['sidProvider' => $this->sidProvider, 'room' => $this->room], true);
        return $pusher;
    }

    /**
     * 获取SocketIO id
     * @return string
     */
    public function getSid(): string
    {
        return $this->sidProvider->getSid($this->id);
    }
}