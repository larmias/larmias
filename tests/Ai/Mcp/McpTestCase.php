<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use LarmiasTest\TestCase;
use NeuronAI\Testing\FakeMcpTransport;

/**
 * MCP 测试基类：构造协议应答序列与工具描述。
 *
 * @internal
 * @coversNothing
 */
abstract class McpTestCase extends TestCase
{
    /**
     * 一条远端工具描述。
     *
     * @return array<string, mixed>
     */
    protected function toolItem(string $name = 'search', string $description = 'Search documents'): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Query text'],
                ],
                'required' => ['query'],
            ],
        ];
    }

    /**
     * 按调用顺序预置应答：initialize → tools/list*n → tools/call*n.
     *
     * @param array<int, array<string, mixed>> $toolItems
     */
    protected function transport(array $toolItems, int $listCalls = 1, int $toolCalls = 0): FakeMcpTransport
    {
        $responses = [[
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => ['tools' => []],
                'serverInfo' => ['name' => 'fake', 'version' => '1.0.0'],
            ],
        ]];

        $id = 2;

        for ($i = 0; $i < $listCalls; ++$i) {
            $responses[] = ['jsonrpc' => '2.0', 'id' => $id++, 'result' => ['tools' => $toolItems]];
        }

        for ($i = 0; $i < $toolCalls; ++$i) {
            $responses[] = [
                'jsonrpc' => '2.0',
                'id' => $id++,
                'result' => ['content' => [['type' => 'text', 'text' => 'ok']]],
            ];
        }

        return new FakeMcpTransport(...$responses);
    }
}
