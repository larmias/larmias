<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Server\Annotation\Handler\McpToolAnnotationHandler;
use Larmias\Ai\Mcp\Server\Annotation\McpTool;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Di\Container;
use LarmiasTest\Ai\Mcp\Server\Fixtures\AnnotatedTool;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class McpToolAnnotationHandlerTest extends TestCase
{
    public function testAnnotationRegistersOverrideNameAndDescription(): void
    {
        $registry = new ToolRegistry(new Container());
        $handler = new McpToolAnnotationHandler($registry);

        $handler->collect([
            'type' => 'class',
            'class' => AnnotatedTool::class,
            'annotation' => McpTool::class,
            'value' => [new McpTool(name: 'annotated', description: 'Annotated test tool.')],
        ]);
        $handler->handle();

        $tool = $registry->find('annotated');

        $this->assertNotNull($tool);
        $this->assertSame('Annotated test tool.', $tool->description);
        $this->assertNull($registry->find('annotated_internal'));
    }
}
