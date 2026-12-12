<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Closure;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Client\McpToolkit;
use Larmias\Ai\Mcp\Client\Support\CallSequencer;
use LarmiasTest\Ai\Fixtures\SampleService;
use LarmiasTest\Ai\Fixtures\SampleTool;
use NeuronAI\MCP\McpClient;
use NeuronAI\MCP\McpException;
use NeuronAI\Testing\FakeMcpTransport;
use NeuronAI\Tools\ToolOutput;
use PHPUnit\Framework\Attributes\Group;

use function str_contains;

#[Group('unit')]
/**
 * MCP 工具包的过滤、前缀与结果转换。
 *
 * @internal
 * @coversNothing
 */
class McpToolkitTest extends McpTestCase
{
    public function testInvocationSendsToolCallAndReturnsOutput(): void
    {
        $this->runInCoroutine(function (): void {
            $transport = $this->transport([$this->toolItem('search')], 1, 1);
            $tool = $this->toolkit($transport)->tools()[0];

            $tool->setInputs(['query' => 'hello']);
            $tool->execute();

            $output = $tool->getResult();

            $this->assertInstanceOf(ToolOutput::class, $output);
            $this->assertSame('ok', (string) $output);

            $transport->assertToolCalled('search', 1);
            $transport->assertSent(static fn (array $data): bool => ($data['params']['arguments'] ?? null) === ['query' => 'hello']);
        });
    }

    public function testToolsAreFreshInstancesOnEveryResolve(): void
    {
        $this->runInCoroutine(function (): void {
            $toolkit = $this->toolkit($this->transport([$this->toolItem('search')], 2));

            $first = $toolkit->tools()[0];
            $second = $toolkit->tools()[0];

            $this->assertNotSame($first, $second);
            $this->assertSame($first->getName(), $second->getName());
        });
    }

    public function testWithCallbackPatchesNamedTool(): void
    {
        $this->runInCoroutine(function (): void {
            $toolkit = $this->toolkit($this->transport([$this->toolItem('search', 'Remote description')]));

            $tools = $toolkit->with('search', static fn ($tool) => $tool->setDescription('Local description'))->tools();

            $this->assertSame('Local description', $tools[0]->getDescription());
        });
    }

    public function testAddedLocalToolsAreAppended(): void
    {
        $this->runInCoroutine(function (): void {
            $toolkit = $this->toolkit($this->transport([$this->toolItem('search')]));

            $tools = $toolkit->add(new SampleTool(new SampleService('local')))->tools();

            $this->assertCount(2, $tools);
            $this->assertSame('sample_lookup', $tools[1]->getName());
        });
    }

    public function testRemoteToolsAreMountedWithPrefix(): void
    {
        $this->runInCoroutine(function (): void {
            $toolkit = new McpToolkit(
                'fake',
                $this->client($this->transport([$this->toolItem('search')])),
                new CallSequencer(),
                'gh.',
                '远程检索服务的用法说明'
            );

            $tools = $toolkit->tools();

            $this->assertSame('gh_search', $tools[0]->getName());
            $this->assertSame('远程检索服务的用法说明', $toolkit->guidelines());
        });
    }

    public function testToolListIsCachedWithinTtl(): void
    {
        $transport = $this->transport([$this->toolItem('search')]);
        $toolkit = $this->toolkit($transport);

        $first = $toolkit->tools()[0];
        $second = $toolkit->tools()[0];

        $this->assertNotSame($first, $second);
        $this->assertSame('search', $second->getName());
        $transport->assertToolsListCalled(1);
    }

    public function testZeroCacheTtlRefetchesToolList(): void
    {
        $transport = $this->transport([$this->toolItem('search')], 2);
        $toolkit = new McpToolkit('fake', $this->client($transport), new CallSequencer(), null, null, 0.0);

        $toolkit->tools();
        $toolkit->tools();

        $transport->assertToolsListCalled(2);
    }

    public function testRequiredServerFailureIsWrapped(): void
    {
        $toolkit = new McpToolkit(
            'down',
            static fn (): McpClient => throw new McpException('unreachable'),
            new CallSequencer()
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('tools/list');

        $toolkit->tools();
    }

    public function testOptionalServerFailureFallsBackToLocalTools(): void
    {
        $toolkit = new McpToolkit(
            'down',
            static fn (): McpClient => throw new McpException('unreachable'),
            new CallSequencer(),
            null,
            null,
            60.0,
            false
        );

        $toolkit->add(new SampleTool(new SampleService('local')));

        $tools = $toolkit->tools();

        $this->assertCount(1, $tools);
        $this->assertSame('sample_lookup', $tools[0]->getName());
    }

    public function testOptionalToolCallFailureBecomesToolOutputError(): void
    {
        // 初始化与 tools/list 有应答，tools/call 没有应答，调用时抛 McpException
        $transport = $this->transport([$this->toolItem('search')], 1, 0);
        $toolkit = new McpToolkit('fake', $this->client($transport), new CallSequencer(), null, null, 60.0, false);
        $tool = $toolkit->tools()[0];

        $tool->setInputs(['query' => 'hello']);
        $tool->execute();

        $output = $tool->getResult();

        $this->assertInstanceOf(ToolOutput::class, $output);
        $this->assertTrue($output->isError());
        $this->assertTrue(str_contains((string) $output, 'failed'));
    }

    public function testSanitizedToolNamesMustBeUnique(): void
    {
        $toolkit = new McpToolkit(
            'fake',
            $this->client($this->transport([$this->toolItem('a.b'), $this->toolItem('a/b')])),
            new CallSequencer(),
            'x.'
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('normalization');

        $toolkit->tools();
    }

    public function testToolListAndCallShareTheSameSequencer(): void
    {
        $sequencer = new class extends CallSequencer {
            /**
             * @var array<int, string>
             */
            public array $keys = [];

            public function run(string $key, Closure $callback): mixed
            {
                $this->keys[] = $key;

                return $callback();
            }
        };

        $transport = $this->transport([$this->toolItem('search')], 1, 1);
        $toolkit = new McpToolkit('fake', $this->client($transport), $sequencer);
        $tool = $toolkit->tools()[0];

        $tool->setInputs(['query' => 'hello']);
        $tool->execute();

        $this->assertSame(['fake', 'fake'], $sequencer->keys);
    }

    protected function toolkit(FakeMcpTransport $transport): McpToolkit
    {
        return new McpToolkit('fake', $this->client($transport), new CallSequencer());
    }

    protected function client(FakeMcpTransport $transport): McpClient
    {
        return new McpClient(['transport' => $transport]);
    }
}
