<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Server\Contracts\McpNotificationBroadcasterInterface;
use Larmias\Ai\Mcp\Server\Http\Sse\SseHub;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;
use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Registry\PromptRegistry;
use Larmias\Ai\Mcp\Server\Registry\ResourceRegistry;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Ai\Mcp\Server\Session\ArraySessionStore;
use Larmias\Di\Container;
use Larmias\HttpServer\Contracts\SseHandlerInterface;
use LarmiasTest\Ai\Mcp\Server\Fixtures\ReadmeResource;
use LarmiasTest\Ai\Mcp\Server\Fixtures\RecordingBroadcaster;
use LarmiasTest\Ai\Mcp\Server\Fixtures\TemplatedResource;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Stringable;

#[Group('unit')]
/**
 * MCP 服务端的资源订阅与变更推送。
 *
 * @internal
 * @coversNothing
 */
class McpResourceSubscriptionTest extends TestCase
{
    public function testCapabilitiesAdvertiseSubscribe(): void
    {
        $result = $this->protocol(new RecordingBroadcaster())->handle($this->request('initialize', [
            'protocolVersion' => '2025-06-18',
        ]));

        $this->assertTrue($result['payload']['result']['capabilities']['resources']['subscribe']);
    }

    public function testSubscribeReceivesResourceUpdated(): void
    {
        $broadcaster = new RecordingBroadcaster();
        $protocol = $this->protocol($broadcaster);
        $session = $this->session($protocol);

        $subscribe = $protocol->handle(
            $this->request('resources/subscribe', ['uri' => 'file:///readme']),
            $session
        );

        $this->assertSame([], $subscribe['payload']['result']);

        $this->assertSame(1, $protocol->notifyResourceUpdated('file:///readme'));
        $this->assertCount(1, $broadcaster->messages);
        $this->assertSame($session, $broadcaster->messages[0]['session']);
        $this->assertSame(
            'notifications/resources/updated',
            $broadcaster->messages[0]['message']['method']
        );
        $this->assertSame('file:///readme', $broadcaster->messages[0]['message']['params']['uri']);
    }

    public function testTemplatedUriCanBeSubscribed(): void
    {
        $broadcaster = new RecordingBroadcaster();
        $protocol = $this->protocol($broadcaster);
        $session = $this->session($protocol);

        $protocol->handle(
            $this->request('resources/subscribe', ['uri' => 'file:///logs/app.log']),
            $session
        );

        $this->assertSame(1, $protocol->notifyResourceUpdated('file:///logs/app.log'));
        $this->assertSame('file:///logs/app.log', $broadcaster->messages[0]['message']['params']['uri']);
    }

    public function testUnsubscribeStopsNotifications(): void
    {
        $broadcaster = new RecordingBroadcaster();
        $protocol = $this->protocol($broadcaster);
        $session = $this->session($protocol);

        $protocol->handle($this->request('resources/subscribe', ['uri' => 'file:///readme']), $session);
        $protocol->handle($this->request('resources/unsubscribe', ['uri' => 'file:///readme']), $session);

        $this->assertSame(0, $protocol->notifyResourceUpdated('file:///readme'));
        $this->assertSame([], $broadcaster->messages);
    }

    public function testOnlySubscribedSessionsReceiveUpdates(): void
    {
        $broadcaster = new RecordingBroadcaster();
        $protocol = $this->protocol($broadcaster);
        $first = $this->session($protocol);
        $second = $this->session($protocol);

        $protocol->handle($this->request('resources/subscribe', ['uri' => 'file:///readme']), $first);
        $protocol->handle($this->request('resources/subscribe', ['uri' => 'file:///logs/a.log']), $second);

        $this->assertSame(1, $protocol->notifyResourceUpdated('file:///readme'));
        $this->assertCount(1, $broadcaster->messages);
        $this->assertSame($first, $broadcaster->messages[0]['session']);
    }

    public function testStatelessClientNeedsAnIdentityToSubscribe(): void
    {
        $result = $this->protocol(new RecordingBroadcaster())->handle($this->request('resources/subscribe', [
            'uri' => 'file:///readme',
        ]));

        $this->assertSame(ErrorCode::INVALID_REQUEST, $result['payload']['error']['code']);
    }

    public function testUnknownSessionCannotSubscribe(): void
    {
        $broadcaster = new RecordingBroadcaster();
        $protocol = $this->protocol($broadcaster);

        $result = $protocol->handle(
            $this->request('resources/subscribe', ['uri' => 'file:///readme']),
            'client-a'
        );

        $this->assertSame(ErrorCode::INVALID_REQUEST, $result['payload']['error']['code']);
        $this->assertSame(0, $protocol->notifyResourceUpdated('file:///readme'));
        $this->assertSame([], $broadcaster->messages);
    }

    public function testSubscribeUnknownResourceFails(): void
    {
        $protocol = $this->protocol(new RecordingBroadcaster());

        $result = $protocol->handle($this->request('resources/subscribe', [
            'uri' => 'file:///missing',
        ]), $this->session($protocol));

        $this->assertSame(ErrorCode::RESOURCE_NOT_FOUND, $result['payload']['error']['code']);
    }

    public function testSubscribeRequiresUri(): void
    {
        $result = $this->protocol(new RecordingBroadcaster())->handle($this->request('resources/subscribe'));

        $this->assertSame(ErrorCode::INVALID_PARAMS, $result['payload']['error']['code']);
    }

    public function testEndSessionClearsSubscriptions(): void
    {
        $protocol = $this->protocol(new RecordingBroadcaster());
        $session = $this->session($protocol);

        $protocol->handle($this->request('resources/subscribe', ['uri' => 'file:///readme']), $session);
        $protocol->endSession($session);

        $this->assertSame(0, $protocol->notifyResourceUpdated('file:///readme'));
    }

    public function testUnknownSessionCannotEndAnotherClient(): void
    {
        $protocol = $this->protocol(new RecordingBroadcaster());
        $session = $this->session($protocol);

        $protocol->handle($this->request('resources/subscribe', ['uri' => 'file:///readme']), $session);
        $protocol->endSession('client-a');

        $this->assertSame(1, $protocol->notifyResourceUpdated('file:///readme'));
    }

    public function testNotifyWithoutBroadcasterReturnsZero(): void
    {
        $protocol = $this->protocol(null);

        $protocol->handle($this->request('resources/subscribe', ['uri' => 'file:///readme']), $this->session($protocol));

        $this->assertSame(0, $protocol->notifyResourceUpdated('file:///readme'));
    }

    public function testCloseSessionEndsOnlyThatSessionStreams(): void
    {
        $makeHandler = static function () {
            return new class implements SseHandlerInterface {
                /**
                 * @var array<int, string>
                 */
                public array $ends = [];

                public function write(string|Stringable $data): bool
                {
                    return true;
                }

                public function send(array|string|Stringable $data): bool
                {
                    return true;
                }

                public function end(string|Stringable $data = ''): void
                {
                    $this->ends[] = (string) $data;
                }

                public function isEnd(): bool
                {
                    return false;
                }
            };
        };

        $first = $makeHandler();
        $second = $makeHandler();
        $other = $makeHandler();
        $hub = new SseHub();
        $hub->attach('s1', $first);
        $hub->attach('s1', $second);
        $hub->attach('s2', $other);

        $this->assertSame(2, $hub->closeSession('s1', 'bye'));
        $this->assertSame(0, $hub->count('s1'));
        $this->assertSame(1, $hub->count('s2'));
        $this->assertSame(['bye'], $first->ends);
        $this->assertSame(['bye'], $second->ends);
        $this->assertSame([], $other->ends);
    }

    public function testCloseAllEndsEveryStream(): void
    {
        $handler = new class implements SseHandlerInterface {
            /**
             * @var array<int, string>
             */
            public array $ends = [];

            public function write(string|Stringable $data): bool
            {
                return true;
            }

            /**
             * @param array<int, mixed>|string|Stringable $data
             */
            public function send(array|string|Stringable $data): bool
            {
                return true;
            }

            public function end(string|Stringable $data = ''): void
            {
                $this->ends[] = (string) $data;
            }

            public function isEnd(): bool
            {
                return false;
            }
        };

        $hub = new SseHub();
        $hub->attach('s1', $handler);
        $hub->attach('s2', $handler);

        $this->assertSame(2, $hub->closeAll('bye'));
        $this->assertSame(['bye', 'bye'], $handler->ends);
        $this->assertSame(0, $hub->count());
    }

    protected function protocol(?McpNotificationBroadcasterInterface $broadcaster): McpProtocol
    {
        $container = new Container();

        $resources = new ResourceRegistry($container);
        $resources->registerClass(ReadmeResource::class);
        $resources->registerClass(TemplatedResource::class);

        return new McpProtocol(
            new ToolRegistry($container),
            $resources,
            new PromptRegistry($container),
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

    /**
     * 会话标识只能由 initialize 签发，客户端自报的标识不可信.
     */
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
