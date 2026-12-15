<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\WebSocket\ConnectionInterface;
use Larmias\Contracts\WebSocket\FrameInterface;
use Larmias\Contracts\WebSocket\OnCloseInterface;
use Larmias\Contracts\WebSocket\OnMessageInterface;
use Larmias\Contracts\WebSocket\OnOpenInterface;
use Larmias\Contracts\Worker\OnWorkerStopInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\WebSocketServer\Contracts\ConnectionManagerInterface;
use Throwable;

class Server implements OnOpenInterface, OnMessageInterface, OnCloseInterface, OnWorkerStopInterface
{
    public function __construct(
        protected ContainerInterface $container,
        protected ConnectionManagerInterface $connectionManager,
        protected HandlerManager $handlerManager
    ) {
    }

    /**
     * 连接打开事件.
     */
    public function onOpen(ConnectionInterface $connection): void
    {
        $id = $connection->getId();
        $this->connectionManager->add($connection);
        $success = false;
        $handler = null;
        try {
            $handler = $this->handlerManager->set($id);
            $handler->onOpen();
            $success = true;
        } finally {
            if (! $success) {
                if ($handler !== null) {
                    try {
                        $handler->onClose();
                    } catch (Throwable) {
                    }
                }
                $this->handlerManager->delete($id);
                $this->connectionManager->removeConnection($connection);
                $connection->close();
            }
        }
    }

    /**
     * 接收消息事件.
     */
    public function onMessage(ConnectionInterface $connection, FrameInterface $frame): void
    {
        $this->handlerManager->get($connection->getId())
            ?->onMessage($frame);
    }

    /**
     * 连接关闭事件.
     */
    public function onClose(ConnectionInterface $connection): void
    {
        $id = $connection->getId();
        $handler = $this->handlerManager->get($id);
        try {
            $handler?->onClose();
        } finally {
            $this->handlerManager->delete($id);
            $this->connectionManager->removeConnection($connection);
        }
    }

    /**
     * 工作进程停止事件.
     */
    public function onWorkerStop(WorkerInterface $worker): void
    {
        $this->handlerManager->close();
    }
}
