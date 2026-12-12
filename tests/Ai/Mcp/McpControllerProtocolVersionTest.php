<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Server\Http\Controller\McpController;
use Larmias\Ai\Mcp\Server\Http\Sse\SseHub;
use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Registry\PromptRegistry;
use Larmias\Ai\Mcp\Server\Registry\ResourceRegistry;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Ai\Mcp\Server\Session\ArraySessionStore;
use Larmias\Config\Config;
use Larmias\Di\Container;
use Larmias\Http\Message\ServerRequest;
use Larmias\Http\Message\ServerResponse;
use Larmias\Http\Message\Uri;
use Larmias\HttpServer\Message\Request;
use Larmias\HttpServer\Message\Response;
use LarmiasTest\HttpServer\Stub\MemoryContext;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ServerRequestInterface;

#[Group('unit')]
/**
 * MCP 端点对 MCP-Protocol-Version 的校验。
 *
 * @internal
 * @coversNothing
 */
class McpControllerProtocolVersionTest extends TestCase
{
    protected function setUp(): void
    {
        MemoryContext::reset();
    }

    public function testUnsupportedProtocolVersionIsRejected(): void
    {
        $response = $this->controller('2020-01-01')->handle();

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('MCP-Protocol-Version', (string) $response->getBody());
    }

    public function testSupportedProtocolVersionIsAccepted(): void
    {
        $response = $this->controller('2025-06-18')->handle();

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testMissingProtocolVersionIsAllowed(): void
    {
        $response = $this->controller(null)->handle();

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testDeleteAlsoValidatesProtocolVersion(): void
    {
        $response = $this->controller('2020-01-01', 'DELETE')->end();

        $this->assertSame(400, $response->getStatusCode());
    }

    protected function controller(?string $version, string $method = 'POST'): McpController
    {
        $context = new MemoryContext();
        $headers = $version === null ? [] : ['MCP-Protocol-Version' => $version];

        $serverRequest = ServerRequest::create([
            'method' => $method,
            'uri' => (new Uri())->withScheme('https')->withHost('example.com')->withPath('/mcp'),
            'header' => $headers,
            'rawBody' => '{"jsonrpc":"2.0","id":1,"method":"ping"}',
            'protocolVersion' => '1.1',
        ]);
        $context->set(ServerRequestInterface::class, $serverRequest);

        $config = new Config([
            'ai' => ['mcp' => ['server' => ['protocol' => ['versions' => ['2025-06-18']]]]],
        ]);

        $container = new Container();

        $protocol = new McpProtocol(
            new ToolRegistry($container),
            new ResourceRegistry($container),
            new PromptRegistry($container),
            new ArraySessionStore(60),
            false,
            ['name' => 'test', 'version' => '1.0.0'],
            ['2025-06-18']
        );

        return new McpController(
            new Request($context),
            new Response($context, new ServerResponse()),
            $protocol,
            $config,
            new SseHub()
        );
    }
}
