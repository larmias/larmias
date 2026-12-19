<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Message\ToolDefinition;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Di\Container;
use LarmiasTest\Ai\Fixtures\SampleTool;
use LarmiasTest\Ai\Mcp\Server\Fixtures\EchoTool;
use LarmiasTest\Ai\Mcp\Server\Fixtures\StatefulTool;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class ToolRegistryTest extends TestCase
{
    public function testRegisterHandlerClass(): void
    {
        $registry = new ToolRegistry(new Container());
        $registry->registerClass(EchoTool::class);

        $tool = $registry->find('echo');

        $this->assertNotNull($tool);
        $this->assertSame('Echo the provided text.', $tool->description);
        $this->assertSame('hi', ($tool->handler)(['text' => 'hi']));
    }

    public function testDuplicateToolNameIsRejected(): void
    {
        $registry = new ToolRegistry(new Container());
        $registry->registerClass(EchoTool::class);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('already registered');

        $registry->registerClass(EchoTool::class);
    }

    public function testInvalidToolNameIsRejected(): void
    {
        $registry = new ToolRegistry(new Container());

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('must match');

        $registry->register(new ToolDefinition('bad name', '', [], static fn (): mixed => null));
    }

    public function testAiToolIsAdapted(): void
    {
        $registry = new ToolRegistry(new Container());
        $registry->registerClass(SampleTool::class);

        $tool = $registry->find('sample_lookup');

        $this->assertNotNull($tool);
        $this->assertSame('object', $tool->schema['type']);
        $this->assertSame('from-container', ($tool->handler)([]));
    }

    public function testAiToolAdapterCreatesFreshInstancePerCall(): void
    {
        StatefulTool::$instances = 0;
        $registry = new ToolRegistry(new Container());
        $registry->registerClass(StatefulTool::class);

        $tool = $registry->find('stateful');
        $this->assertNotNull($tool);

        // 读取元数据会实例化一次，之后每次调用都必须新建实例
        $before = StatefulTool::$instances;

        $this->assertSame('A', ($tool->handler)(['text' => 'A']));
        $this->assertSame('B', ($tool->handler)(['text' => 'B']));
        $this->assertSame($before + 2, StatefulTool::$instances);
    }
}
