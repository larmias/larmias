<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Protocol\ClientRequester;
use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Protocol\ServerRequestRegistry;
use Larmias\Ai\Mcp\Server\Registry\PromptRegistry;
use Larmias\Ai\Mcp\Server\Registry\ResourceRegistry;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Ai\Mcp\Server\Session\ArraySessionStore;
use Larmias\Di\Container;
use LarmiasTest\Ai\Mcp\Server\Fixtures\RecordingBroadcaster;
use LarmiasTest\Ai\Mcp\Server\Fixtures\SessionAwareTool;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('unit')]
/**
 * MCP 服务端向客户端发起的反向请求。
 *
 * @internal
 * @coversNothing
 */
class McpClientRequestTest extends TestCase
{
    public function testRegistryResolvesAndTakesResponse(): void
    {
        $registry = new ServerRequestRegistry();
        $registry->register(1, 'session-1', 5.0);

        $this->assertSame(1, $registry->pendingCount());
        $this->assertTrue($registry->resolve(1, ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['roots' => []]], 'session-1'));

        $response = $registry->take(1);

        $this->assertNotNull($response);
        $this->assertSame(['roots' => []], $response['result']);
        // 取走即删除
        $this->assertNull($registry->take(1));
        $this->assertSame(0, $registry->pendingCount());
    }

    public function testRegistryRejectsUnknownId(): void
    {
        $registry = new ServerRequestRegistry();

        $this->assertFalse($registry->resolve(99, ['jsonrpc' => '2.0', 'id' => 99, 'result' => []], 'session-1'));
    }

    public function testRegistryRejectsAnotherSession(): void
    {
        $registry = new ServerRequestRegistry();
        $registry->register(1, 'session-1', 5.0);

        // 别的会话不能抢答发给 session-1 的反向请求
        $this->assertFalse($registry->resolve(1, ['jsonrpc' => '2.0', 'id' => 1, 'result' => []], 'session-2'));
        $this->assertNull($registry->take(1));
    }

    public function testRequesterSendsRequestAndAwaitsResponse(): void
    {
        $registry = new ServerRequestRegistry();
        $broadcaster = new RecordingBroadcaster();
        $requester = new ClientRequester($registry, $broadcaster, 5.0);

        $id = $requester->send('session-1', 'roots/list');

        $this->assertCount(1, $broadcaster->messages);
        $this->assertSame('session-1', $broadcaster->messages[0]['session']);
        $this->assertSame('roots/list', $broadcaster->messages[0]['message']['method']);
        $this->assertSame($id, $broadcaster->messages[0]['message']['id']);

        $registry->resolve($id, [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => ['roots' => [['uri' => 'file:///workspace']]],
        ], 'session-1');

        $this->assertSame(
            ['roots' => [['uri' => 'file:///workspace']]],
            $requester->await($id)
        );
    }

    public function testRequesterSurfacesClientError(): void
    {
        $registry = new ServerRequestRegistry();
        $requester = new ClientRequester($registry, new RecordingBroadcaster(), 5.0);

        $id = $requester->send('session-1', 'sampling/createMessage', ['maxTokens' => 8]);
        $registry->resolve($id, [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -1, 'message' => 'User rejected sampling'],
        ], 'session-1');

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('User rejected sampling');

        $requester->await($id);
    }

    public function testRequesterTimesOutWithoutResponse(): void
    {
        $requester = new ClientRequester(new ServerRequestRegistry(), new RecordingBroadcaster(), 0.0);

        $id = $requester->send('session-1', 'roots/list');

        $this->expectException(AiException::class);

        $requester->await($id);
    }

    public function testRequesterNeedsBroadcaster(): void
    {
        $requester = new ClientRequester(new ServerRequestRegistry());

        $this->expectException(AiException::class);

        $requester->send('session-1', 'roots/list');
    }

    public function testRequesterNeedsSessionId(): void
    {
        $requester = new ClientRequester(new ServerRequestRegistry(), new RecordingBroadcaster(), 5.0);

        $this->expectException(AiException::class);

        $requester->send(null, 'roots/list');
    }

    public function testProtocolResolvesClientResponse(): void
    {
        $registry = new ServerRequestRegistry();
        $registry->register(7, 'session-1', 5.0);

        $result = $this->protocol($registry)->handle([
            'jsonrpc' => '2.0',
            'id' => 7,
            'result' => ['roots' => [['uri' => 'file:///ws']]],
        ], 'session-1');

        $this->assertNull($result['payload']);

        $response = $registry->take(7);

        $this->assertNotNull($response);
        $this->assertSame(['roots' => [['uri' => 'file:///ws']]], $response['result']);
    }

    public function testProtocolIgnoresResponseFromAnotherSession(): void
    {
        $registry = new ServerRequestRegistry();
        $registry->register(7, 'session-1', 5.0);

        $this->protocol($registry)->handle([
            'jsonrpc' => '2.0',
            'id' => 7,
            'result' => ['roots' => [['uri' => 'file:///ws']]],
        ], 'session-2');

        $this->assertNull($registry->take(7));
    }

    public function testRequestContextCarriesSessionId(): void
    {
        $container = new Container();
        $tools = new ToolRegistry($container);
        $tools->registerClass(SessionAwareTool::class);

        $protocol = new McpProtocol(
            $tools,
            new ResourceRegistry($container),
            new PromptRegistry($container),
            new ArraySessionStore(60),
            false,
            ['name' => 'test', 'version' => '1.0.0'],
            ['2025-06-18']
        );

        $result = $protocol->handle([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'whoami', 'arguments' => []],
        ], 'session-9');

        $this->assertSame('session-9', $result['payload']['result']['content'][0]['text']);
    }

    protected function protocol(?ServerRequestRegistry $registry = null): McpProtocol
    {
        $container = new Container();

        return new McpProtocol(
            new ToolRegistry($container),
            new ResourceRegistry($container),
            new PromptRegistry($container),
            new ArraySessionStore(60),
            false,
            ['name' => 'test', 'version' => '1.0.0'],
            ['2025-06-18'],
            50,
            null,
            null,
            null,
            null,
            $registry
        );
    }
}
