<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Emitter;

use Larmias\Contracts\ContainerInterface;
use Larmias\WebSocketServer\Contracts\PusherInterface;
use Larmias\WebSocketServer\Contracts\RoomInterface;
use Larmias\WebSocketServer\Contracts\SidProviderInterface;

use function method_exists;

trait Emitter
{
    protected int $id = -1;

    protected ContainerInterface $container;

    protected SidProviderInterface $sidProvider;

    protected RoomInterface $room;

    /**
     * 给sid发送数据.
     */
    public function to(...$values): PusherInterface
    {
        return $this->makePusher()->to(...$values)->except($this->getSid());
    }

    /**
     * 给房间内的sid发送数据.
     */
    public function in(...$values): PusherInterface
    {
        return $this->makePusher()->in(...$values);
    }

    /**
     * 发送事件消息.
     */
    public function emit(string $event, ...$data): void
    {
        $this->makePusher()->to($this->getSid())->emit($event, ...$data);
    }

    /**
     * 获取SocketIO id.
     */
    public function getSid(): string
    {
        return $this->sidProvider->getSid($this->id);
    }

    protected function makePusher(): PusherInterface
    {
        $params = [
            'sidProvider' => $this->sidProvider,
            'room' => $this->room,
        ];
        if (method_exists($this, 'getNamespace')) {
            $params['nsp'] = $this->getNamespace();
        }
        /* @var PusherInterface $pusher */
        return $this->container->make(PusherInterface::class, $params, true);
    }
}
