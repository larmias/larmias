<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Annotation;

use Attribute;

/**
 * 标记一个类为 MCP 资源处理器，类需要实现 McpResourceHandlerInterface。
 */
#[Attribute(Attribute::TARGET_CLASS)]
class McpResource
{
}
