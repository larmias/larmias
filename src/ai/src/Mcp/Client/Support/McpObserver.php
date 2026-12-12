<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Client\Support;

use Larmias\Ai\Mcp\Events\McpServerEvent;
use Larmias\Ai\Mcp\Events\McpToolCallEvent;
use Larmias\Ai\Mcp\Events\McpToolProgressEvent;
use Larmias\Ai\Mcp\Events\McpToolsListChangedEvent;
use NeuronAI\Tools\ToolOutput;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function is_scalar;
use function is_string;
use function sprintf;

/**
 * MCP 连接与调用的日志、事件出口。
 *
 * 两个依赖都可选：没有安装日志或事件组件时静默跳过，不影响工具调用。
 */
class McpObserver
{
    public function __construct(
        private readonly ?LoggerInterface $logger = null,
        private readonly ?EventDispatcherInterface $dispatcher = null,
    ) {
    }

    public function server(string $server, bool $connected, ?Throwable $error = null): void
    {
        if ($connected) {
            $this->logger?->info(sprintf('MCP server [%s] connected.', $server));
        } elseif ($error === null) {
            $this->logger?->info(sprintf('MCP server [%s] disconnected.', $server));
        } else {
            $this->logger?->warning(sprintf('MCP server [%s] failed: %s', $server, $error->getMessage()));
        }

        $this->dispatcher?->dispatch(new McpServerEvent($server, $connected, $error));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function tool(
        string $server,
        string $tool,
        array $arguments,
        float $duration,
        ?ToolOutput $output = null,
        ?Throwable $error = null,
    ): void {
        if ($error === null) {
            $this->logger?->debug(sprintf(
                'MCP tool [%s] on server [%s] finished in %.3fs.',
                $tool,
                $server,
                $duration
            ));
        } else {
            $this->logger?->warning(sprintf(
                'MCP tool [%s] on server [%s] failed in %.3fs: %s',
                $tool,
                $server,
                $duration,
                $error->getMessage()
            ));
        }

        $this->dispatcher?->dispatch(new McpToolCallEvent(
            $server,
            $tool,
            $arguments,
            $duration,
            $error === null,
            $output,
            $error
        ));
    }

    /**
     * 远端工具上报的进度通知。
     *
     * @param array<string, mixed> $params
     */
    public function progress(string $server, string $tool, array $params): void
    {
        $progress = $params['progress'] ?? null;
        $total = $params['total'] ?? null;
        $message = is_string($params['message'] ?? null) ? $params['message'] : null;

        $this->logger?->debug(sprintf(
            'MCP tool [%s] on server [%s] progress: %s%s',
            $tool,
            $server,
            is_scalar($progress) ? (string) $progress : 'n/a',
            is_scalar($total) ? ' / ' . $total : ''
        ));

        $this->dispatcher?->dispatch(new McpToolProgressEvent($server, $tool, $progress, $total, $message));
    }

    /**
     * 服务端通知工具列表已变更，本地工具列表缓存随之失效。
     */
    public function toolsChanged(string $server): void
    {
        $this->logger?->debug(sprintf('MCP server [%s] announced a tools/list change.', $server));

        $this->dispatcher?->dispatch(new McpToolsListChangedEvent($server));
    }
}
