<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\McpManager;
use Larmias\Ai\Mcp\Client\Support\McpClientAdapter;
use Larmias\Ai\Mcp\Events\McpToolProgressEvent;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Sync\LockerInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Fixtures\FakeLocker;
use LarmiasTest\Ai\Fixtures\StubMcpTransport;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Throwable;

#[Group('unit')]
/**
 * MCP 客户端的进度通知与取消。
 *
 * @internal
 * @coversNothing
 */
class McpClientProgressAndCancelTest extends TestCase
{
    public function testToolCallForwardsProgressNotifications(): void
    {
        $transport = (new StubMcpTransport())->on('tools/call', static function (array $request): array {
            $token = $request['params']['_meta']['progressToken'] ?? null;

            return [
                [
                    'jsonrpc' => '2.0',
                    'method' => 'notifications/progress',
                    'params' => ['progressToken' => $token, 'progress' => 1, 'total' => 2, 'message' => 'half'],
                ],
                // 不是本次请求的 token，必须被忽略
                [
                    'jsonrpc' => '2.0',
                    'method' => 'notifications/progress',
                    'params' => ['progressToken' => 'other', 'progress' => 9],
                ],
                StubMcpTransport::reply($request, ['content' => [['type' => 'text', 'text' => 'done']]]),
            ];
        });

        $client = $this->manager($transport)->client('docs');
        $this->assertInstanceOf(McpClientAdapter::class, $client);

        $received = [];
        $response = $client->callToolWithProgress('slow', [], static function (array $params) use (&$received): void {
            $received[] = $params;
        });

        $this->assertSame('done', $response['result']['content'][0]['text']);
        $this->assertCount(1, $received);
        $this->assertSame(1, $received[0]['progress']);

        $call = null;
        foreach ($transport->getSent() as $message) {
            if (($message['method'] ?? null) === 'tools/call') {
                $call = $message;
            }
        }

        $this->assertIsArray($call);
        $this->assertNotEmpty($call['params']['_meta']['progressToken']);
        $this->assertNull($client->activeRequestId());
    }

    public function testCancelSendsCancelledNotification(): void
    {
        $transport = (new StubMcpTransport())->on(
            'tools/call',
            static fn (array $request): array => StubMcpTransport::reply($request, [
                'content' => [['type' => 'text', 'text' => 'done']],
            ])
        );

        $manager = $this->manager($transport);
        $client = $manager->client('docs');
        $this->assertInstanceOf(McpClientAdapter::class, $client);

        // 模拟另一个协程在等待响应期间发起取消
        $cancelled = null;
        $transport->beforeReceive = function () use ($manager, &$cancelled): void {
            $cancelled = $manager->cancel('docs');
        };

        $client->callToolWithProgress('slow');

        $this->assertTrue($cancelled);

        $message = null;
        foreach ($transport->getSent() as $sent) {
            if (($sent['method'] ?? null) === 'notifications/cancelled') {
                $message = $sent;
            }
        }

        $this->assertIsArray($message);
        // initialize 是第 1 个请求，被取消的是第 2 个
        $this->assertSame(2, $message['params']['requestId']);
    }

    public function testCancelWithoutConnectedServerReturnsFalse(): void
    {
        $manager = $this->manager(new StubMcpTransport());

        $this->assertFalse($manager->cancel('ghost'));
    }

    public function testCancelWithoutActiveRequestReturnsFalse(): void
    {
        $manager = $this->manager(new StubMcpTransport());
        $manager->client('docs');

        $this->assertFalse($manager->cancel('docs'));
    }

    public function testActiveRequestIsClearedWhenSendFails(): void
    {
        $transport = new class extends StubMcpTransport {
            public function send(array $data): void
            {
                if (($data['method'] ?? null) === 'tools/list') {
                    throw new RuntimeException('send failed');
                }

                parent::send($data);
            }
        };

        $manager = $this->manager($transport);
        $client = $manager->client('docs');
        $this->assertInstanceOf(McpClientAdapter::class, $client);

        try {
            $client->listTools();
            $this->fail('A send() failure must propagate.');
        } catch (Throwable) {
            // 预期
        }

        // 发送失败后没有在途请求，取消必须返回 false 而不是对残留 id 发通知
        $this->assertNull($client->activeRequestId());
        $this->assertFalse($manager->cancel('docs'));
    }

    public function testToolkitForwardsProgressEvent(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            /**
             * @var array<int, object>
             */
            public array $events = [];

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }
        };

        $transport = (new StubMcpTransport())
            ->on('tools/list', static fn (array $request): array => StubMcpTransport::reply($request, [
                'tools' => [[
                    'name' => 'slow',
                    'description' => 'Slow tool',
                    'inputSchema' => ['type' => 'object', 'properties' => []],
                ]],
            ]))
            ->on('tools/call', static function (array $request): array {
                $token = $request['params']['_meta']['progressToken'] ?? null;

                return [
                    [
                        'jsonrpc' => '2.0',
                        'method' => 'notifications/progress',
                        'params' => ['progressToken' => $token, 'progress' => 2, 'total' => 2],
                    ],
                    StubMcpTransport::reply($request, ['content' => [['type' => 'text', 'text' => 'done']]]),
                ];
            });

        $manager = $this->manager($transport, $dispatcher);
        $tools = $manager->toolkit('docs')->tools();

        $this->assertCount(1, $tools);
        $tools[0]();

        $methods = [];
        foreach ($transport->getSent() as $sent) {
            $methods[] = (string) ($sent['method'] ?? 'response');
        }

        $this->assertSame(['initialize', 'notifications/initialized', 'tools/list', 'tools/call'], $methods);

        $progress = [];
        foreach ($dispatcher->events as $event) {
            if ($event instanceof McpToolProgressEvent) {
                $progress[] = $event;
            }
        }

        $this->assertCount(1, $progress);
        $this->assertSame('docs', $progress[0]->server);
        $this->assertSame('slow', $progress[0]->tool);
        $this->assertSame(2, $progress[0]->progress);
        $this->assertSame(2, $progress[0]->total);
    }

    protected function manager(
        StubMcpTransport $transport,
        ?EventDispatcherInterface $dispatcher = null
    ): McpManager {
        $config = new Config([
            'ai' => [
                'mcp' => [
                    'client' => ['timeout' => 30],
                    'servers' => ['docs' => ['transport' => $transport]],
                ],
                'http' => ['client' => 'curl'],
            ],
        ]);

        $container = new Container();
        $container->bind(ConfigInterface::class, $config);
        $container->bind(LockerInterface::class, new FakeLocker());

        if ($dispatcher !== null) {
            $container->bind(EventDispatcherInterface::class, $dispatcher);
        }

        return new McpManager($container, $config, new HttpClientFactory($container, $config));
    }
}
