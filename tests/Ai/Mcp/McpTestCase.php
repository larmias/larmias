<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Client\Support\CallSequencer;
use LarmiasTest\Ai\Fixtures\FakeLocker;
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
        $responses = [$this->initializeResponse(1)];
        $id = 2;

        for ($i = 0; $i < $listCalls; ++$i) {
            $responses[] = $this->toolsResponse($id++, $toolItems);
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

    /**
     * @return array<string, mixed>
     */
    protected function initializeResponse(int $id = 1): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => ['tools' => []],
                'serverInfo' => ['name' => 'fake', 'version' => '1.0.0'],
            ],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $toolItems
     * @return array<string, mixed>
     */
    protected function toolsResponse(int $id, array $toolItems): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $toolItems]];
    }

    /**
     * 单测里的串行器始终带锁替身，避免在协程引擎下因缺少协程锁而报错。
     */
    protected function sequencer(): CallSequencer
    {
        return new CallSequencer(new FakeLocker());
    }
}
