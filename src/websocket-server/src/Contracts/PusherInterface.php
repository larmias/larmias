<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Contracts;

interface PusherInterface
{
    /**
     * 给sid发送数据
     * @param ...$values
     * @return PusherInterface
     */
    public function to(...$values): PusherInterface;

    /**
     * 给房间内的sid发送数据
     * @param ...$values
     * @return PusherInterface
     */
    public function in(...$values): PusherInterface;

    /**
     * 排除指定的sid
     * @param ...$values
     * @return PusherInterface
     */
    public function except(...$values): PusherInterface;

    /**
     * 发送事件消息
     * @param string $event
     * @param ...$data
     * @return void
     */
    public function emit(string $event, ...$data): void;
}