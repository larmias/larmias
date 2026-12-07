<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\WebSocket\ConnectionInterface;
use Larmias\Contracts\WebSocket\FrameInterface;
use Larmias\WebSocketServer\Contracts\ConnectionManagerInterface;
use Larmias\WebSocketServer\Contracts\EventInterface;
use Larmias\WebSocketServer\Contracts\PusherInterface;
use Larmias\WebSocketServer\Contracts\SidProviderInterface;
use Larmias\WebSocketServer\CoreMiddleware\WebSocketCoreMiddleware;
use Larmias\Contracts\CoreMiddlewareInterface;
use Closure;

abstract class AbstractHandler
{
    /**
     * @var CoreMiddlewareInterface
     */
    protected CoreMiddlewareInterface $coreMiddleware;

    /*
     * 初始化
     */
    public function __construct(
        protected ContainerInterface         $container,
        protected ConnectionManagerInterface $connectionManager,
        protected SidProviderInterface       $sidProvider,
        protected EventInterface             $event,
        protected int                        $id)
    {
        $this->coreMiddleware = $this->container->make(WebSocketCoreMiddleware::class);
        if (method_exists($this, 'initialize')) {
            $this->container->invoke([$this, 'initialize']);
        }
    }

    /**
     * 推送数据
     * @param mixed $data
     * @return void
     */
    public function push(mixed $data): void
    {
        $this->makePusher()
            ->to($this->getSid())
            ->push($data);
    }

    /**
     * @return PusherInterface
     */
    public function makePusher(): PusherInterface
    {
        /** @var PusherInterface $pusher */
        $pusher = $this->container->make(PusherInterface::class, ['sidProvider' => $this->sidProvider, 'room' => null], true);
        return $pusher;
    }

    /**
     * 中间件调度
     * @param FrameInterface $frame
     * @param Closure $handler
     * @return mixed
     */
    public function dispatch(FrameInterface $frame, Closure $handler): mixed
    {
        return $this->coreMiddleware->dispatch($frame, function (FrameInterface $frame) use ($handler) {
            return $handler($frame);
        });
    }

    /**
     * 获取SocketIO id
     * @return string
     */
    public function getSid(): string
    {
        return $this->sidProvider->getSid($this->id);
    }

    /*
     * 获取当前请求连接
     */
    public function getConnection(): ConnectionInterface
    {
        return $this->connectionManager->get($this->id);
    }

    /*
     * 关闭连接
     */
    public function close(): bool
    {
        $this->getConnection()->close();
        return true;
    }
}