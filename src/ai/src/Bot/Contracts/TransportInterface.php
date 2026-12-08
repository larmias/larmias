<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Contracts;

use Larmias\Ai\Bot\Exceptions\BotException;

/**
 * 机器人通道的底层传输抽象。
 *
 * 默认实现是 WebSocket 长连接，上层只依赖「发送文本帧 / 拉取文本帧」两件事，
 * 便于替换为测试桩或其它通道。
 */
interface TransportInterface
{
    /**
     * 建立连接。
     *
     * @throws BotException
     */
    public function connect(): bool;

    public function isConnected(): bool;

    /**
     * 是否为事件循环驱动的异步模式。
     *
     * 异步模式下 receive() 依赖事件循环持续运行，在没有协程的阻塞调用中会永远等不到数据。
     */
    public function isAsync(): bool;

    /**
     * 发送一个文本帧（完整 JSON），失败返回 false。
     */
    public function send(string $payload): bool;

    /**
     * 拉取一条文本帧，超时返回 null。
     *
     * @param null|float $timeout 秒，null 表示使用实现默认值
     */
    public function receive(?float $timeout = null): ?string;

    /**
     * 关闭连接。
     */
    public function close(): void;
}
