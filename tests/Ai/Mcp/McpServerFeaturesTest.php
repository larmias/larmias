<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Server\Contracts\McpNotificationBroadcasterInterface;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;
use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Registry\PromptRegistry;
use Larmias\Ai\Mcp\Server\Registry\ResourceRegistry;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Ai\Mcp\Server\Session\ArraySessionStore;
use Larmias\Di\Container;
use LarmiasTest\Ai\Mcp\Server\Fixtures\CompletablePrompt;
use LarmiasTest\Ai\Mcp\Server\Fixtures\OutputSchemaTool;
use LarmiasTest\Ai\Mcp\Server\Fixtures\RecordingBroadcaster;
use LarmiasTest\Ai\Mcp\Server\Fixtures\TemplatedResource;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;

use function array_column;
use function count;
use function str_repeat;

#[Group('unit')]
/**
 * 服务端的 capabilities、completion、logging 与变更通知。
 *
 * @internal
 * @coversNothing
 */
class McpServerFeaturesTest extends TestCase
{
    public function testCapabilitiesAdvertiseListChangedAndLogging(): void
    {
        $capabilities = $this->protocol()->handle($this->request('initialize', [
            'protocolVersion' => '2025-06-18',
        ]))['payload']['result']['capabilities'];

        $this->assertTrue($capabilities['tools']['listChanged']);
        $this->assertTrue($capabilities['resources']['listChanged']);
        $this->assertTrue($capabilities['prompts']['listChanged']);
        $this->assertArrayHasKey('logging', $capabilities);
    }

    public function testToolOutputSchemaIsExposed(): void
    {
        $tools = $this->protocol()->handle($this->request('tools/list'))['payload']['result']['tools'];

        $this->assertSame(['structured'], array_column($tools, 'name'));
        $this->assertSame('boolean', $tools[0]['outputSchema']['properties']['ok']['type']);
    }

    public function testPromptCompletionFiltersByPrefix(): void
    {
        $result = $this->protocol()->handle($this->request('completion/complete', [
            'ref' => ['type' => 'ref/prompt', 'name' => 'greet'],
            'argument' => ['name' => 'name', 'value' => 'A'],
        ]));

        $this->assertSame(['Ada', 'Alan'], $result['payload']['result']['completion']['values']);
    }

    public function testCompletionIsCappedWithHasMore(): void
    {
        $result = $this->protocol()->handle($this->request('completion/complete', [
            'ref' => ['type' => 'ref/prompt', 'name' => 'greet'],
            'argument' => ['name' => 'many', 'value' => ''],
        ]));

        $completion = $result['payload']['result']['completion'];

        $this->assertCount(100, $completion['values']);
        $this->assertSame(150, $completion['total']);
        $this->assertTrue($completion['hasMore']);
    }

    public function testResourceTemplateCompletion(): void
    {
        $result = $this->protocol()->handle($this->request('completion/complete', [
            'ref' => ['type' => 'ref/resource', 'uri' => 'file:///files/{+path}'],
            'argument' => ['name' => 'path', 'value' => ''],
        ]));

        $this->assertSame(
            ['a.txt', 'b.txt', 'c.log'],
            $result['payload']['result']['completion']['values']
        );
    }

    public function testCompletionWithoutCallbackReturnsEmpty(): void
    {
        $result = $this->protocol()->handle($this->request('completion/complete', [
            'ref' => ['type' => 'ref/resource', 'uri' => 'file:///a.b/{id}'],
            'argument' => ['name' => 'id', 'value' => '1'],
        ]));

        $this->assertSame([], $result['payload']['result']['completion']['values']);
    }

    public function testCompletionRequiresArgumentName(): void
    {
        $result = $this->protocol()->handle($this->request('completion/complete', [
            'ref' => ['type' => 'ref/prompt', 'name' => 'greet'],
            'argument' => ['value' => 'A'],
        ]));

        $this->assertSame(ErrorCode::INVALID_PARAMS, $result['payload']['error']['code']);
    }

    public function testLoggingLevelCanBeSet(): void
    {
        $protocol = $this->protocol();
        $session = $this->session($protocol);

        $result = $protocol->handle($this->request('logging/setLevel', ['level' => 'debug']), $session);

        $this->assertSame([], $result['payload']['result']);
        $this->assertSame('debug', $protocol->loggingLevel($session));
        $this->assertNull($protocol->loggingLevel('session-2'));
    }

    public function testUnknownSessionCannotSetLoggingLevel(): void
    {
        $result = $this->protocol()->handle($this->request('logging/setLevel', ['level' => 'debug']), 'session-1');

        $this->assertSame(ErrorCode::INVALID_REQUEST, $result['payload']['error']['code']);
    }

    public function testLogMessagesBelowTheConfiguredLevelAreDropped(): void
    {
        $broadcaster = new RecordingBroadcaster();
        $protocol = $this->protocol($broadcaster);
        $session = $this->session($protocol);

        $protocol->handle($this->request('logging/setLevel', ['level' => 'warning']), $session);

        $this->assertFalse($protocol->notifyLogMessage('info', ['message' => 'hi'], $session));
        $this->assertTrue($protocol->notifyLogMessage('error', ['message' => 'boom'], $session));
        $this->assertCount(1, $broadcaster->messages);
        $this->assertSame('error', $broadcaster->messages[0]['message']['params']['level']);
    }

    public function testInvalidLoggingLevelIsRejected(): void
    {
        $result = $this->protocol()->handle($this->request('logging/setLevel', ['level' => 'verbose']));

        $this->assertSame(ErrorCode::INVALID_PARAMS, $result['payload']['error']['code']);
    }

    public function testListChangedNotificationsAreBroadcast(): void
    {
        $broadcaster = new RecordingBroadcaster();
        $protocol = $this->protocol($broadcaster);

        $this->assertTrue($protocol->notifyToolsListChanged());
        $this->assertTrue($protocol->notifyResourcesListChanged('session-1'));
        $this->assertTrue($protocol->notifyPromptsListChanged());

        $this->assertCount(3, $broadcaster->messages);
        $this->assertSame('notifications/tools/list_changed', $broadcaster->messages[0]['message']['method']);
        $this->assertArrayNotHasKey('params', $broadcaster->messages[0]['message']);
        $this->assertSame('session-1', $broadcaster->messages[1]['session']);
        $this->assertSame('notifications/prompts/list_changed', $broadcaster->messages[2]['message']['method']);
    }

    public function testLogMessageNotification(): void
    {
        $broadcaster = new RecordingBroadcaster();

        $this->assertTrue($this->protocol($broadcaster)->notifyLogMessage('info', ['message' => 'hi'], 'session-1'));

        $message = $broadcaster->messages[0];

        $this->assertSame('notifications/message', $message['message']['method']);
        $this->assertSame('info', $message['message']['params']['level']);
        $this->assertSame(['message' => 'hi'], $message['message']['params']['data']);
        $this->assertSame('session-1', $message['session']);
    }

    public function testNotificationsReturnFalseWithoutBroadcaster(): void
    {
        $protocol = $this->protocol();

        $this->assertFalse($protocol->notifyToolsListChanged());
        $this->assertFalse($protocol->notifyLogMessage('info', []));
    }

    public function testCompletionValuesAreLimitedToCandidates(): void
    {
        $result = $this->protocol()->handle($this->request('completion/complete', [
            'ref' => ['type' => 'ref/prompt', 'name' => 'greet'],
            'argument' => ['name' => 'name', 'value' => 'Z'],
        ]));

        $this->assertSame(0, count($result['payload']['result']['completion']['values']));
    }

    public function testOversizedResponseIsRejected(): void
    {
        $protocol = $this->protocol();
        $protocol->setMaxPayloadSize(100);

        $result = $protocol->handle($this->request('resources/read', [
            'uri' => 'file:///files/' . str_repeat('a', 500),
        ]));

        $this->assertSame(ErrorCode::RESPONSE_TOO_LARGE, $result['payload']['error']['code']);
    }

    public function testPayloadLimitCanBeDisabled(): void
    {
        $protocol = $this->protocol();
        $protocol->setMaxPayloadSize(0);

        $result = $protocol->handle($this->request('resources/read', [
            'uri' => 'file:///files/' . str_repeat('a', 500),
        ]));

        $this->assertCount(1, $result['payload']['result']['contents']);
    }

    protected function protocol(?McpNotificationBroadcasterInterface $broadcaster = null): McpProtocol
    {
        $container = new Container();

        $tools = new ToolRegistry($container);
        $tools->registerClass(OutputSchemaTool::class);

        $resources = new ResourceRegistry($container);
        $resources->registerClass(TemplatedResource::class);

        $prompts = new PromptRegistry($container);
        $prompts->registerClass(CompletablePrompt::class);

        return new McpProtocol(
            $tools,
            $resources,
            $prompts,
            new ArraySessionStore(60),
            false,
            ['name' => 'test', 'version' => '1.0.0'],
            ['2025-06-18'],
            50,
            null,
            null,
            null,
            $broadcaster
        );
    }

    protected function session(McpProtocol $protocol): string
    {
        $result = $protocol->handle($this->request('initialize', ['protocolVersion' => '2025-06-18']));

        return $result['session']->id;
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
