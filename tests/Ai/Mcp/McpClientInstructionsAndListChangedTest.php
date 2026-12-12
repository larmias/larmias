<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\McpManager;
use Larmias\Ai\Mcp\Events\McpToolsListChangedEvent;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Sync\LockerInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Fixtures\FakeLocker;
use LarmiasTest\Ai\Fixtures\StubMcpTransport;
use LarmiasTest\TestCase;
use NeuronAI\Tools\ToolInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_map;
use function array_values;

#[Group('unit')]
/**
 * MCP 客户端的 initialize.instructions 与 tools/list_changed。
 *
 * @internal
 * @coversNothing
 */
class McpClientInstructionsAndListChangedTest extends TestCase
{
    public function testInstructionsAreCapturedFromInitialize(): void
    {
        $manager = $this->manager($this->transportWithInstructions());

        $this->assertSame('Use the tools carefully.', $manager->instructions('docs'));
    }

    public function testGuidelinesMergesServerInstructions(): void
    {
        $transport = $this->transportWithInstructions()
            ->on('tools/list', static fn (array $request): array => StubMcpTransport::reply($request, [
                'tools' => [[
                    'name' => 'echo',
                    'description' => 'Echo',
                    'inputSchema' => ['type' => 'object', 'properties' => []],
                ]],
            ]));

        $toolkit = $this->manager($transport, null, ['guidelines' => 'Call only when needed.'])->toolkit('docs');

        // 未解析客户端时只返回配置的 guidelines，不得为了读说明而建连
        $this->assertSame('Call only when needed.', $toolkit->guidelines());
        $this->assertSame([], $transport->getSent());

        $toolkit->tools();

        $this->assertSame(
            "Call only when needed.\n\nUse the tools carefully.",
            $toolkit->guidelines()
        );
    }

    public function testToolsListChangedInvalidatesCache(): void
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

        $lists = 0;

        $transport = $this->transportWithInstructions()
            ->on('tools/list', static function (array $request) use (&$lists): array {
                ++$lists;
                $name = $lists === 1 ? 'alpha' : 'beta';

                return StubMcpTransport::reply($request, [
                    'tools' => [[
                        'name' => $name,
                        'description' => $name,
                        'inputSchema' => ['type' => 'object', 'properties' => []],
                    ]],
                ]);
            })
            ->on('tools/call', static fn (array $request): array => [
                ['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed'],
                StubMcpTransport::reply($request, ['content' => [['type' => 'text', 'text' => 'done']]]),
            ]);

        $toolkit = $this->manager($transport, $dispatcher)->toolkit('docs');

        $this->assertSame(['alpha'], $this->toolNames($toolkit->tools()));

        // 调用期间收到 tools/list_changed，下一次取列表必须重新拉取
        $toolkit->tools()[0]();
        $this->assertSame(['beta'], $this->toolNames($toolkit->tools()));

        $transport->assertMethodSent('tools/list', 2);

        $changed = array_filter(
            $dispatcher->events,
            static fn (object $event): bool => $event instanceof McpToolsListChangedEvent
        );

        $this->assertCount(1, $changed);
        $this->assertSame('docs', array_values($changed)[0]->server);
    }

    protected function transportWithInstructions(): StubMcpTransport
    {
        return (new StubMcpTransport())->on(
            'initialize',
            static fn (array $request): array => StubMcpTransport::reply($request, [
                'protocolVersion' => '2025-06-18',
                'capabilities' => ['tools' => []],
                'serverInfo' => ['name' => 'stub', 'version' => '1.0.0'],
                'instructions' => 'Use the tools carefully.',
            ])
        );
    }

    /**
     * @param array<int, ToolInterface> $tools
     * @return array<int, string>
     */
    protected function toolNames(array $tools): array
    {
        return array_map(static fn ($tool): string => $tool->getName(), $tools);
    }

    /**
     * @param array<string, mixed> $server
     */
    protected function manager(
        StubMcpTransport $transport,
        ?EventDispatcherInterface $dispatcher = null,
        array $server = []
    ): McpManager {
        $config = new Config([
            'ai' => [
                'mcp' => [
                    'client' => ['timeout' => 30],
                    'servers' => ['docs' => ['transport' => $transport] + $server],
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
