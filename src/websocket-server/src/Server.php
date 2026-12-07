<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\WebSocket\OnOpenInterface;
use Larmias\Contracts\WebSocket\OnMessageInterface;
use Larmias\Contracts\WebSocket\OnCloseInterface;
use Larmias\Contracts\WebSocket\ConnectionInterface;
use Larmias\Contracts\WebSocket\FrameInterface;
use Larmias\Contracts\Worker\OnWorkerStopInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\WebSocketServer\Contracts\ConnectionManagerInterface;

class Server implements OnOpenInterface, OnMessageInterface, OnCloseInterface, OnWorkerStopInterface
{
    public function __construct(
        protected ContainerInterface         $container,
        protected ConnectionManagerInterface $connectionManager,
        protected HandlerManager             $handlerManager
    )
    {
    }

    /**
     * 连接打开事件
     * @param ConnectionInterface $connection
     * @return void
     */
    public function onOpen(ConnectionInterface $connection): void
    {
        $this->connectionManager->add($connection);
        $this->handlerManager->set($connection->getId())
            ->onOpen();
    }

    /**
     * 接收消息事件
     * @param ConnectionInterface $connection
     * @param FrameInterface $frame
     * @return void
     */
    public function onMessage(ConnectionInterface $connection, FrameInterface $frame): void
    {
        $this->handlerManager->get($connection->getId())
            ?->onMessage($frame);
    }

    /**
     * 连接关闭事件
     * @param ConnectionInterface $connection
     * @return void
     */
    public function onClose(ConnectionInterface $connection): void
    {
        $this->handlerManager->get($connection->getId())
            ?->onClose();
        $this->connectionManager->removeConnection($connection);
        $this->handlerManager->delete($connection->getId());
    }

    /**
     * 工作进程停止事件
     * @param WorkerInterface $worker
     * @return void
     */
    public function onWorkerStop(WorkerInterface $worker): void
    {
        $this->handlerManager->close();
    }
}