<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\McpManager;
use Larmias\Ai\Mcp\Client\McpToolkit;
use Larmias\Client\Runtime;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Sync\LockerInterface;
use Larmias\Di\Container;
use Larmias\Engine\Swoole\Coroutine as SwooleCoroutine;
use LarmiasTest\Ai\Fixtures\FakeLocker;
use LarmiasTest\Ai\Fixtures\SampleTool;
use LarmiasTest\Ai\Fixtures\StubMcpTransport;
use NeuronAI\MCP\McpClient;
use NeuronAI\Testing\FakeMcpTransport;
use PHPUnit\Framework\Attributes\Group;

use function array_map;

#[Group('unit')]
/**
 * MCP 客户端的配置装配与缓存。
 *
 * @internal
 * @coversNothing
 */
class McpManagerTest extends McpTestCase
{
    public function testNamesMergeAgentSideAndServerSide(): void
    {
        $this->runInCoroutine(function (): void {
            $manager = $this->manager([
                'alpha' => ['command' => 'php', 'agents' => ['sample']],
                'beta' => ['command' => 'php', 'agents' => ['*']],
                'gamma' => ['command' => 'php'],
            ], ['sample' => ['mcp' => ['delta']]]);

            $this->assertSame(['delta', 'alpha', 'beta'], $manager->names('sample'));
            $this->assertSame(['alpha', 'beta', 'gamma'], $manager->names());
        });
    }

    public function testAgentWithoutMcpDeclaresNothing(): void
    {
        $this->runInCoroutine(function (): void {
            $manager = $this->manager(['alpha' => ['command' => 'php']]);

            $this->assertSame([], $manager->names('sample'));
            $this->assertSame([], $manager->toolkits('sample'));
        });
    }

    public function testUnknownServerIsRejected(): void
    {
        $this->expectException(AiException::class);

        $this->runInCoroutine(function (): void {
            $this->manager([])->toolkit('ghost');
        });
    }

    public function testServerWithoutTransportIsRejected(): void
    {
        $this->expectException(AiException::class);

        $this->runInCoroutine(function (): void {
            $this->manager(['broken' => ['only' => ['search']]])->toolkit('broken');
        });
    }

    public function testClientIsReusedWithinWorker(): void
    {
        $this->runInCoroutine(function (): void {
            $manager = $this->manager([
                'fake' => ['transport' => $this->transport([])],
            ]);

            $this->assertSame($manager->client('fake'), $manager->client('fake'));
            $this->assertInstanceOf(McpClient::class, $manager->client('fake'));
        });
    }

    public function testToolkitAppliesPrefixAndOnlyFilter(): void
    {
        $this->runInCoroutine(function (): void {
            $manager = $this->manager([
                'fake' => [
                    'transport' => $this->transport([
                        $this->toolItem('search'),
                        $this->toolItem('write', 'Write a file'),
                    ]),
                    'prefix' => 'f.',
                    'only' => ['search'],
                ],
            ]);

            $toolkit = $manager->toolkit('fake');

            $this->assertInstanceOf(McpToolkit::class, $toolkit);

            $names = array_map(static fn ($tool): string => $tool->getName(), $toolkit->tools());

            $this->assertSame(['f_search'], $names);
        });
    }

    public function testToolkitDoesNotOpenSessionUntilToolsAreResolved(): void
    {
        $this->runInCoroutine(function (): void {
            $transport = $this->transport([$this->toolItem('search')]);
            $toolkit = $this->manager(['fake' => ['transport' => $transport]])->toolkit('fake');

            $this->assertFalse($transport->isConnected());

            $toolkit->tools();

            $this->assertTrue($transport->isConnected());
        });
    }

    public function testOptionalServerSkipsToolsWhenSessionCannotStart(): void
    {
        $this->runInCoroutine(function (): void {
            $manager = $this->manager([
                'fake' => [
                    // 没有预置应答，initialize 握手会直接失败
                    'transport' => new FakeMcpTransport(),
                    'required' => false,
                ],
            ]);

            $this->assertSame([], $manager->toolkit('fake')->tools());
        });
    }

    public function testOptionalServerFailureIsCachedWithinTtl(): void
    {
        $this->runInCoroutine(function (): void {
            $listCalls = 0;

            $transport = (new StubMcpTransport())->on(
                'tools/list',
                static function (array $request) use (&$listCalls): array {
                    ++$listCalls;

                    return StubMcpTransport::fail($request, -32603, 'boom');
                }
            );

            $manager = $this->manager([
                'fake' => ['transport' => $transport, 'required' => false, 'cache_ttl' => 60],
            ]);

            $toolkit = $manager->toolkit('fake');

            $this->assertSame([], $toolkit->tools());
            $this->assertSame([], $toolkit->tools());
            $this->assertSame(1, $listCalls);
        });
    }

    public function testHealthCheckSerializesListRequest(): void
    {
        $this->runInCoroutine(function (): void {
            // 串行器只在协程上下文启用，测试里显式绑定 Swoole 协程并从全局状态恢复
            $previous = Runtime::getCoroutine();
            Runtime::setCoroutine(new SwooleCoroutine());

            try {
                $locker = new FakeLocker();
                $manager = $this->manager(
                    ['fake' => ['transport' => $this->transport([$this->toolItem('search')])]],
                    [],
                    $locker
                );

                $this->assertSame(['fake' => true], $manager->healthCheck('fake'));
                $this->assertSame([
                    ['lock', 'mcp:client:fake'],
                    ['unlock', 'mcp:client:fake'],
                    ['lock', 'fake'],
                    ['unlock', 'fake'],
                ], $locker->events);
            } finally {
                Runtime::setCoroutine($previous);
            }
        });
    }

    public function testNamesResolveAliasWhenAgentClassIsPassed(): void
    {
        $this->runInCoroutine(function (): void {
            $manager = $this->manager(
                ['fake' => ['transport' => $this->transport([]), 'agents' => ['support']]],
                ['support' => ['class' => 'App\Agents\SupportAgent', 'mcp' => ['fake']]]
            );

            $this->assertSame(['fake'], $manager->names('App\Agents\SupportAgent'));
        });
    }

    public function testDisconnectForcesReconnectAndRefetchesTools(): void
    {
        $this->runInCoroutine(function (): void {
            $transport = $this->transport([$this->toolItem('search')]);
            $manager = $this->manager(['fake' => ['transport' => $transport]]);
            $toolkit = $manager->toolkit('fake');

            $toolkit->tools();

            // 新会话的请求 id 从 1 重新开始，重连应答也要按新的序号预置
            $transport->addResponses(
                $this->initializeResponse(1),
                $this->toolsResponse(2, [$this->toolItem('search')])
            );

            $manager->disconnect('fake');
            $toolkit->tools();

            $transport->assertToolsListCalled(2);
        });
    }

    public function testHealthCheckReportsServerState(): void
    {
        $this->runInCoroutine(function (): void {
            $manager = $this->manager([
                'ok' => ['transport' => $this->transport([$this->toolItem('search')])],
                'down' => ['transport' => new FakeMcpTransport()],
            ]);

            $this->assertSame(['ok' => true, 'down' => false], $manager->healthCheck());
        });
    }

    public function testExcludeFilterDropsNamedTool(): void
    {
        $this->runInCoroutine(function (): void {
            $manager = $this->manager([
                'fake' => [
                    'transport' => $this->transport([
                        $this->toolItem('search'),
                        $this->toolItem('write', 'Write a file'),
                    ]),
                    'exclude' => ['write'],
                ],
            ]);

            $names = array_map(static fn ($tool): string => $tool->getName(), $manager->toolkit('fake')->tools());

            $this->assertSame(['search'], $names);
        });
    }

    public function testAgentMapFormScopesToolsPerAgent(): void
    {
        $this->runInCoroutine(function (): void {
            $transport = $this->transport([
                $this->toolItem('search'),
                $this->toolItem('write', 'Write a file'),
            ], 2);

            $manager = $this->manager(
                ['fake' => ['transport' => $transport]],
                [
                    'support' => ['mcp' => ['fake' => ['only' => ['write'], 'prefix' => 's_']]],
                    'viewer' => ['mcp' => ['fake' => ['only' => ['search'], 'prefix' => 'v_']]],
                ]
            );

            $names = static fn (array $toolkits): array => array_map(
                static fn ($toolkit): string => $toolkit->tools()[0]->getName(),
                $toolkits
            );

            $this->assertSame(['s_write'], $names($manager->toolkits('support')));
            $this->assertSame(['v_search'], $names($manager->toolkits('viewer')));
        });
    }

    public function testAutoApproveConfigControlsDefaultApproval(): void
    {
        $this->runInCoroutine(function (): void {
            $manager = $this->manager([
                'fake' => [
                    'transport' => $this->transport([$this->toolItem('search')]),
                    'auto_approve' => true,
                ],
            ]);

            $tools = $manager->toolkit('fake')->tools();
            $this->assertSame(false, $tools[0]->requiresApproval());
        });
    }

    public function testAgentAutoApproveOverrideWinsOverServerConfig(): void
    {
        $this->runInCoroutine(function (): void {
            $manager = $this->manager(
                [
                    'fake' => [
                        'transport' => $this->transport([$this->toolItem('search')], 2),
                        'auto_approve' => true,
                    ],
                ],
                [
                    'strict' => ['mcp' => ['fake' => ['auto_approve' => false]]],
                ]
            );

            $this->assertSame(false, $manager->toolkit('fake')->tools()[0]->requiresApproval());
            $this->assertSame(true, $manager->toolkits('strict')[0]->tools()[0]->requiresApproval());
        });
    }

    public function testServerHooksAddToolsWithAndApproval(): void
    {
        $this->runInCoroutine(function (): void {
            $manager = $this->manager([
                'fake' => [
                    'transport' => $this->transport([
                        $this->toolItem('search'),
                        $this->toolItem('write', 'Write a file'),
                    ]),
                    'add' => [SampleTool::class],
                    'approval' => ['search'],
                    'with' => [
                        'write' => static fn ($tool) => $tool->requireApproval(),
                    ],
                ],
            ]);

            $tools = [];
            foreach ($manager->toolkit('fake')->tools() as $tool) {
                $tools[$tool->getName()] = $tool;
            }

            $this->assertArrayHasKey('sample_lookup', $tools);
            $this->assertSame(true, $tools['search']->requiresApproval());
            $this->assertSame(true, $tools['write']->requiresApproval());
        });
    }

    /**
     * @param array<string, mixed> $servers
     * @param array<string, mixed> $agents
     */
    protected function manager(array $servers, array $agents = [], ?FakeLocker $locker = null): McpManager
    {
        $config = new Config([
            'ai' => [
                'agents' => $agents,
                'mcp' => [
                    'client' => ['timeout' => 30],
                    'servers' => $servers,
                ],
                'http' => ['client' => 'curl'],
            ],
        ]);

        $container = new Container();
        $container->bind(ConfigInterface::class, $config);
        $container->bind(LockerInterface::class, $locker ?? new FakeLocker());

        return new McpManager($container, $config, new HttpClientFactory($container, $config));
    }
}
