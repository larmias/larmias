<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Commands;

use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Stdio\StdioServer;
use Larmias\Contracts\ConfigInterface;
use Larmias\Framework\Commands\Command;
use Larmias\Framework\Logger\StdoutLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\StreamOutput;

use function fopen;

/**
 * 通过 stdio 运行 MCP Server，供桌面客户端使用。
 */
class McpServeCommand extends Command
{
    protected string $name = 'mcp:serve';

    public function handle(): void
    {
        /** @var ConfigInterface $config */
        $config = $this->container->get(ConfigInterface::class);

        // 协议只写 STDOUT，运行日志必须改走 STDERR，否则会污染行协议
        $stderr = fopen('php://stderr', 'wb');

        if ($stderr !== false) {
            $this->container->bind(LoggerInterface::class, new StdoutLogger($config, new StreamOutput($stderr)));
        }

        /** @var McpProtocol $protocol */
        $protocol = $this->container->get(McpProtocol::class);

        $server = new StdioServer(
            $protocol,
            (int) $config->get('ai.mcp.server.stdio.max_line_length', 1048576)
        );

        $server->serve();
    }
}
