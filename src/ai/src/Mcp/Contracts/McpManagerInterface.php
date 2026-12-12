<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Contracts;

use NeuronAI\MCP\McpClient;
use NeuronAI\Tools\Toolkits\ToolkitInterface;

/**
 * MCP 客户端管理器：把 ai.mcp.servers 的配置装配成会话与工具包。
 */
interface McpManagerInterface
{
    /**
     * 获取指定名称的 MCP 会话客户端，同一 worker 内复用。
     */
    public function client(string $name): McpClient;

    /**
     * 把某个 MCP 服务的工具包装成可挂到 Agent 的工具包。
     */
    public function toolkit(string $name): ToolkitInterface;

    /**
     * 某个 Agent 需要挂载的 MCP 工具包。
     *
     * @return array<int, ToolkitInterface>
     */
    public function toolkits(string $agent): array;

    /**
     * MCP 服务名：传入 Agent 时合并 Agent 侧声明与服务侧反向声明。
     *
     * @return array<int, string>
     */
    public function names(?string $agent = null): array;

    /**
     * 获取 ai.mcp 配置。
     */
    public function getConfig(?string $key = null, mixed $default = null): mixed;

    /**
     * 关闭指定服务或全部服务的会话；下次访问会重新建连。
     */
    public function disconnect(?string $name = null): void;

    /**
     * 丢弃会话与工具列表缓存，强制重新装配指定服务或全部服务。
     */
    public function refresh(?string $name = null): void;

    /**
     * 主动请求 tools/list 检查服务可用性。
     *
     * @return array<string, bool>
     */
    public function healthCheck(?string $name = null): array;

    /**
     * 设置服务端可访问的工作区，服务端调用 roots/list 时返回。
     *
     * @param array<int, array<string, mixed>> $roots
     */
    public function setRoots(string $name, array $roots): void;

    /**
     * 注册服务端反向请求的处理器（sampling/createMessage、elicitation/create 等）。
     *
     * @param callable(array<string, mixed>): array<string, mixed> $handler
     */
    public function onClientRequest(string $name, string $method, callable $handler): void;

    /**
     * 服务端 initialize 时下发的用法说明；读取会确保会话已建立。
     */
    public function instructions(string $name): ?string;

    /**
     * 取消某个服务当前在途的请求。
     */
    public function cancel(string $name, ?int $requestId = null): bool;

    /**
     * 某个服务声明的资源列表，自动翻页。
     *
     * @return array<int, array<string, mixed>>
     */
    public function resources(string $name): array;

    /**
     * 某个服务声明的资源模板列表，自动翻页。
     *
     * @return array<int, array<string, mixed>>
     */
    public function resourceTemplates(string $name): array;

    /**
     * 读取一个资源，返回 contents 列表。
     *
     * @return array<int, array<string, mixed>>
     */
    public function readResource(string $name, string $uri): array;

    /**
     * 某个服务声明的提示词列表，自动翻页。
     *
     * @return array<int, array<string, mixed>>
     */
    public function prompts(string $name): array;

    /**
     * 获取一个提示词，返回原始 result（description 与 messages）。
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function getPrompt(string $name, string $prompt, array $arguments = []): array;
}
