<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Protocol;

use Larmias\Ai\Mcp\Server\Events\McpServerRequestEvent;
use Larmias\Ai\Mcp\Server\Events\McpServerToolEvent;
use Larmias\Ai\Mcp\Server\Events\McpSessionEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function sprintf;

/**
 * MCP Server 的日志与事件出口。
 */
class McpServerObserver
{
    public function __construct(
        protected ?LoggerInterface $logger = null,
        protected ?EventDispatcherInterface $dispatcher = null,
    ) {
    }

    public function request(
        string $method,
        mixed $id,
        ?string $sessionId,
        float $duration,
        bool $success,
    ): void {
        if ($success) {
            $this->logger?->debug(sprintf('MCP request [%s] finished in %.3fs.', $method, $duration));
        } else {
            $this->logger?->warning(sprintf('MCP request [%s] failed in %.3fs.', $method, $duration));
        }

        $this->dispatcher?->dispatch(new McpServerRequestEvent(
            $method,
            $id,
            $sessionId,
            $duration,
            $success
        ));
    }

    public function tool(string $tool, float $duration, bool $isError): void
    {
        if ($isError) {
            $this->logger?->warning(sprintf('MCP tool [%s] failed in %.3fs.', $tool, $duration));
        } else {
            $this->logger?->debug(sprintf('MCP tool [%s] finished in %.3fs.', $tool, $duration));
        }

        $this->dispatcher?->dispatch(new McpServerToolEvent($tool, $duration, $isError));
    }

    public function session(string $sessionId, string $action): void
    {
        $this->logger?->debug(sprintf('MCP session [%s] %s.', $sessionId, $action));
        $this->dispatcher?->dispatch(new McpSessionEvent($sessionId, $action));
    }

    /**
     * 协议层未预期的异常：原文只进日志，客户端只会收到通用错误.
     */
    public function failure(string $method, Throwable $e): void
    {
        $this->logger?->error(
            sprintf('MCP request [%s] threw %s: %s', $method, $e::class, $e->getMessage()),
            ['exception' => $e]
        );
    }
}
