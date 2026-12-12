<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Annotation;

use Attribute;

/**
 * 标记一个类为 MCP 提示词处理器，类需要实现 McpPromptHandlerInterface。
 */
#[Attribute(Attribute::TARGET_CLASS)]
class McpPrompt
{
}
