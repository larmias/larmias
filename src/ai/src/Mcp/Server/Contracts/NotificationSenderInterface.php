<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

/**
 * 服务端通知出口：JSON 请求下可为空实现，SSE 下写入事件流。
 */
interface NotificationSenderInterface
{
    /**
     * @param array<string, mixed> $message
     */
    public function send(array $message): void;
}
