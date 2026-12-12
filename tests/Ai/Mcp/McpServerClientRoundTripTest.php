<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Registry\PromptRegistry;
use Larmias\Ai\Mcp\Server\Registry\ResourceRegistry;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Ai\Mcp\Server\Session\ArraySessionStore;
use Larmias\Di\Container;
use LarmiasTest\Ai\Mcp\Server\Fixtures\EchoTool;
use LarmiasTest\TestCase;
use NeuronAI\MCP\McpClient;
use NeuronAI\MCP\McpException;
use NeuronAI\MCP\McpTransportInterface;
use PHPUnit\Framework\Attributes\Group;

use function array_column;
use function array_shift;

#[Group('unit')]
/**
 * 用现有 MCP 客户端直接对接 Server 协议，验证请求/响应结构兼容。
 *
 * @internal
 * @coversNothing
 */
class McpServerClientRoundTripTest extends TestCase
{
    public function testClientCanInitializeListAndCallTools(): void
    {
        $protocol = $this->protocol();

        $transport = new class($protocol) implements McpTransportInterface {
            /**
             * @var array<int, array<string, mixed>>
             */
            private array $queue = [];

            public function __construct(private McpProtocol $protocol)
            {
            }

            public function connect(): void
            {
            }

            public function send(array $data): void
            {
                if (! isset($data['method'])) {
                    return;
                }

                $result = $this->protocol->handle($data);

                if ($result['payload'] !== null) {
                    $this->queue[] = $result['payload'];
                }
            }

            public function receive(): array
            {
                if ($this->queue === []) {
                    throw new McpException('No response queued.');
                }

                return array_shift($this->queue);
            }

            public function setProtocolVersion(string $version): void
            {
            }

            public function disconnect(): void
            {
            }
        };

        $client = new McpClient(['transport' => $transport, 'timeout' => 5]);

        $tools = $client->listTools();

        $this->assertSame(['echo'], array_column($tools, 'name'));

        $response = $client->callTool('echo', ['text' => 'hello']);

        $this->assertSame('hello', $response['result']['content'][0]['text']);
    }

    protected function protocol(): McpProtocol
    {
        $registry = new ToolRegistry(new Container());
        $registry->registerClass(EchoTool::class);

        return new McpProtocol(
            $registry,
            new ResourceRegistry(new Container()),
            new PromptRegistry(new Container()),
            new ArraySessionStore(60),
            false,
            ['name' => 'test', 'version' => '1.0.0'],
            ['2025-06-18']
        );
    }
}
