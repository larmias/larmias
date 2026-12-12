<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

/**
 * 服务端向客户端发起反向请求（roots / sampling / elicitation）。
 */
interface McpClientRequesterInterface
{
    /**
     * 询问客户端可访问的工作区根目录。
     *
     * @return array<string, mixed> 协议 result，通常包含 roots
     */
    public function roots(?string $sessionId = null): array;

    /**
     * 请求客户端用它的模型完成一次采样。
     *
     * @param array<string, mixed> $params messages、maxTokens、modelPreferences 等
     * @return array<string, mixed>
     */
    public function sample(?string $sessionId, array $params): array;

    /**
     * 请求客户端向用户发起一次表单交互。
     *
     * @param array<string, mixed> $params message、requestedSchema 等
     * @return array<string, mixed>
     */
    public function elicit(?string $sessionId, array $params): array;

    /**
     * 只发送请求不等待，返回请求 id，配合 await() 使用。
     *
     * @param array<string, mixed> $params
     */
    public function send(?string $sessionId, string $method, array $params = []): int;

    /**
     * 等待 send() 发出的请求响应。
     *
     * @return array<string, mixed> 协议 result
     */
    public function await(int $id): array;
}
