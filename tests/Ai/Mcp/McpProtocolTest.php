<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;
use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Registry\PromptRegistry;
use Larmias\Ai\Mcp\Server\Registry\ResourceRegistry;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Ai\Mcp\Server\Session\ArraySessionStore;
use Larmias\Di\Container;
use LarmiasTest\Ai\Mcp\Server\Fixtures\EchoTool;
use LarmiasTest\Ai\Mcp\Server\Fixtures\FailingTool;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use stdClass;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class McpProtocolTest extends TestCase
{
    public function testInitializeNegotiatesSupportedVersion(): void
    {
        $result = $this->protocol()->handle($this->request('initialize', [
            'protocolVersion' => '2025-06-18',
        ]));

        $this->assertSame('2025-06-18', $result['payload']['result']['protocolVersion']);

        $capabilities = $result['payload']['result']['capabilities'];

        $this->assertSame(['listChanged' => true], $capabilities['tools']);
        $this->assertSame(['listChanged' => true, 'subscribe' => true], $capabilities['resources']);
        $this->assertSame(['listChanged' => true], $capabilities['prompts']);
        $this->assertInstanceOf(stdClass::class, $capabilities['logging']);
        $this->assertSame('test', $result['payload']['result']['serverInfo']['name']);
        // 无状态模式同样签发会话标识，订阅与 SSE 流靠它隔离
        $this->assertNotNull($result['session']);
        $this->assertSame('2025-06-18', $result['session']->protocolVersion);
    }

    public function testInitializeFallsBackToLatestSupportedVersion(): void
    {
        $result = $this->protocol()->handle($this->request('initialize', [
            'protocolVersion' => '2099-01-01',
        ]));

        $this->assertSame('2025-06-18', $result['payload']['result']['protocolVersion']);
    }

    public function testPingReturnsEmptyResult(): void
    {
        $result = $this->protocol()->handle($this->request('ping'));

        $this->assertSame([], $result['payload']['result']);
    }

    public function testToolsListReturnsRegisteredTools(): void
    {
        $result = $this->protocol()->handle($this->request('tools/list'));

        $names = array_column($result['payload']['result']['tools'], 'name');

        $this->assertSame(['echo', 'fail'], $names);
        $this->assertArrayNotHasKey('nextCursor', $result['payload']['result']);
    }

    public function testToolsListIsPaginated(): void
    {
        $protocol = $this->protocol(1);

        $first = $protocol->handle($this->request('tools/list'));
        $second = $protocol->handle($this->request('tools/list', ['cursor' => '1']));

        $this->assertSame('1', $first['payload']['result']['nextCursor']);
        $this->assertArrayNotHasKey('nextCursor', $second['payload']['result']);
        $this->assertSame('fail', $second['payload']['result']['tools'][0]['name']);
    }

    public function testToolsCallReturnsTextContent(): void
    {
        $result = $this->protocol()->handle($this->request('tools/call', [
            'name' => 'echo',
            'arguments' => ['text' => 'hello'],
        ]));

        $this->assertSame('hello', $result['payload']['result']['content'][0]['text']);
        $this->assertArrayNotHasKey('isError', $result['payload']['result']);
    }

    public function testToolsCallRejectsMissingRequiredArgument(): void
    {
        $result = $this->protocol()->handle($this->request('tools/call', [
            'name' => 'echo',
            'arguments' => [],
        ]));

        $this->assertSame(ErrorCode::INVALID_PARAMS, $result['payload']['error']['code']);
    }

    public function testToolFailureBecomesErrorResult(): void
    {
        $result = $this->protocol()->handle($this->request('tools/call', [
            'name' => 'fail',
            'arguments' => [],
        ]));

        $this->assertSame(true, $result['payload']['result']['isError']);
        $this->assertSame('boom', $result['payload']['result']['content'][0]['text']);
    }

    public function testUnknownMethodReturnsMethodNotFound(): void
    {
        $result = $this->protocol()->handle($this->request('unknown/method'));

        $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $result['payload']['error']['code']);
    }

    public function testNotificationHasNoPayload(): void
    {
        $result = $this->protocol()->handle([
            'jsonrpc' => '2.0',
            'method' => 'notifications/initialized',
        ]);

        $this->assertNull($result['payload']);
    }

    public function testBatchReturnsOneResponsePerRequest(): void
    {
        $result = $this->protocol()->handle([
            $this->request('ping', [], 1),
            $this->request('tools/list', [], 2),
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ]);

        $this->assertIsArray($result['payload']);
        $this->assertCount(2, $result['payload']);
        $this->assertSame(1, $result['payload'][0]['id']);
        $this->assertSame(2, $result['payload'][1]['id']);
    }

    public function testEmptyBatchIsInvalid(): void
    {
        $result = $this->protocol()->handle([]);

        $this->assertSame(ErrorCode::INVALID_REQUEST, $result['payload']['error']['code']);
    }

    public function testSessionIsRequiredWhenEnabled(): void
    {
        $protocol = $this->protocol(50, true);

        $init = $protocol->handle($this->request('initialize', ['protocolVersion' => '2025-06-18']));
        $session = $init['session'];

        $this->assertNotNull($session);

        $missing = $protocol->handle($this->request('tools/list'));
        $this->assertSame(ErrorCode::SESSION_NOT_FOUND, $missing['payload']['error']['code']);

        $ok = $protocol->handle($this->request('tools/list'), $session->id);
        $this->assertArrayHasKey('tools', $ok['payload']['result']);

        $protocol->endSession($session->id);

        $after = $protocol->handle($this->request('tools/list'), $session->id);
        $this->assertSame(ErrorCode::SESSION_NOT_FOUND, $after['payload']['error']['code']);
    }

    public function testZeroPageSizeStillPaginates(): void
    {
        $protocol = $this->protocol(0);

        $first = $protocol->handle($this->request('tools/list'));

        $this->assertCount(1, $first['payload']['result']['tools']);
        $this->assertSame('1', $first['payload']['result']['nextCursor']);
    }

    public function testInitializeRejectsSessionWhenStoreIsFull(): void
    {
        $protocol = $this->protocol(50, false, new ArraySessionStore(60, 1));

        $first = $protocol->handle($this->request('initialize', ['protocolVersion' => '2025-06-18'], 1));
        $second = $protocol->handle($this->request('initialize', ['protocolVersion' => '2025-06-18'], 2));

        $this->assertNotNull($first['session']);
        $this->assertSame(ErrorCode::SESSION_LIMIT, $second['payload']['error']['code']);
    }

    protected function protocol(int $pageSize = 50, bool $sessionEnabled = false, ?ArraySessionStore $store = null): McpProtocol
    {
        $registry = new ToolRegistry(new Container());
        $registry->registerClass(EchoTool::class);
        $registry->registerClass(FailingTool::class);

        return new McpProtocol(
            $registry,
            new ResourceRegistry(new Container()),
            new PromptRegistry(new Container()),
            $store ?? new ArraySessionStore(60),
            $sessionEnabled,
            ['name' => 'test', 'version' => '1.0.0'],
            ['2025-06-18', '2024-11-05'],
            $pageSize
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    protected function request(string $method, array $params = [], int $id = 1): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ];
    }
}
