<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\McpManager;
use Larmias\Ai\Mcp\Client\McpToolkit;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Di\Container;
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

    /**
     * @param array<string, mixed> $servers
     * @param array<string, mixed> $agents
     */
    protected function manager(array $servers, array $agents = []): McpManager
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

        return new McpManager($container, $config, new HttpClientFactory($container, $config));
    }
}
