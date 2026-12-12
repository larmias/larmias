<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

/**
 * 服务端主动向客户端推送通知的通道。
 *
 * 与 NotificationSenderInterface 不同：后者只在处理某个请求期间可用，
 * 这里用于任意时刻推送（例如资源变更），由传输层实现。
 */
interface McpNotificationBroadcasterInterface
{
    /**
     * @param null|string $sessionId 为空表示广播给所有会话
     * @param array<string, mixed> $message
     */
    public function broadcast(?string $sessionId, array $message): void;
}
