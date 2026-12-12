<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Registry\PromptRegistry;
use Larmias\Ai\Mcp\Server\Registry\ResourceRegistry;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Ai\Mcp\Server\Session\ArraySessionStore;
use Larmias\Ai\Mcp\Server\Stdio\StdioServer;
use Larmias\Di\Container;
use LarmiasTest\Ai\Mcp\Server\Fixtures\EchoTool;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;

use function explode;
use function fclose;
use function fopen;
use function fwrite;
use function json_decode;
use function rewind;
use function stream_get_contents;
use function trim;

use const JSON_THROW_ON_ERROR;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class StdioServerTest extends TestCase
{
    public function testServeReadsAndWritesJsonLines(): void
    {
        $input = fopen('php://temp', 'w+');
        $output = fopen('php://temp', 'w+');

        fwrite($input, json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18'],
        ], JSON_THROW_ON_ERROR) . "\n");

        fwrite($input, json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
            'params' => [],
        ], JSON_THROW_ON_ERROR) . "\n");

        rewind($input);

        (new StdioServer($this->protocol()))->serve($input, $output);

        rewind($output);
        $lines = explode("\n", trim((string) stream_get_contents($output)));

        $this->assertCount(2, $lines);

        $initialize = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2025-06-18', $initialize['result']['protocolVersion']);

        $list = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('echo', $list['result']['tools'][0]['name']);

        fclose($input);
        fclose($output);
    }

    protected function protocol(): McpProtocol
    {
        $container = new Container();
        $tools = new ToolRegistry($container);
        $tools->registerClass(EchoTool::class);

        return new McpProtocol(
            $tools,
            new ResourceRegistry($container),
            new PromptRegistry($container),
            new ArraySessionStore(60),
            false,
            ['name' => 'test', 'version' => '1.0.0'],
            ['2025-06-18']
        );
    }
}
