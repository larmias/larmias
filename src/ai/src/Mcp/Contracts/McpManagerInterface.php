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
}
