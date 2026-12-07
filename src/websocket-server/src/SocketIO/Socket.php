<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\SocketIO;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\WebSocket\ConnectionInterface;
use Larmias\Http\Message\ServerRequest;
use Larmias\WebSocketServer\Contracts\ConnectionManagerInterface;
use Larmias\WebSocketServer\Contracts\RoomInterface;
use Larmias\WebSocketServer\Contracts\SidProviderInterface;
use Larmias\WebSocketServer\Emitter\Emitter;
use Psr\Http\Message\ServerRequestInterface;

class Socket
{
    use Emitter;

    /**
     * @var bool
     */
    protected bool $closed = false;

    public function __construct(
        protected ConnectionManagerInterface $connectionManager,
        ContainerInterface                   $container,
        RoomInterface                        $room,
        SidProviderInterface                 $sidProvider,
        int                                  $id,
        protected string                     $nsp = '/'
    )
    {
        $this->container = $container;
        $this->room = $room;
        $this->sidProvider = $sidProvider;
        $this->id = $id;
    }

    /**
     * 加入房间.
     * @param array|string $rooms
     * @return self
     */
    public function join(array|string $rooms): self
    {
        $this->room->join($this->getSid(), $rooms);
        return $this;
    }

    /**
     * 离开房间.
     * @param array|string $rooms
     * @return self
     */
    public function leave(array|string $rooms): self
    {
        $this->room->leave($this->getSid(), $rooms);
        return $this;
    }

    /**
     * 获取连接id
     * @return int
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * 获取当前命名空间
     * @return string
     */
    public function getNamespace(): string
    {
        return $this->nsp;
    }

    /**
     * 获取当前连接
     * @return ConnectionInterface
     */
    public function getConnection(): ConnectionInterface
    {
        return $this->connectionManager->get($this->id);
    }

    /**
     * 获取当前请求
     * @return ServerRequestInterface
     */
    public function getRequest(): ServerRequestInterface
    {
        return ServerRequest::loadFromRequest($this->getConnection()->getRequest());
    }

    public function getRoom(): RoomInterface
    {
        return $this->room;
    }

    /**
     * 是否已关闭连接
     * @return bool
     */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * 关闭连接
     * @return bool
     */
    public function close(): bool
    {
        if ($this->closed) {
            return true;
        }

        $this->closed = true;

        return $this->getConnection()->close();
    }
}