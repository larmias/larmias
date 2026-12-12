<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Annotation;

use Attribute;

/**
 * 标记一个类为 MCP Server 工具。
 *
 * 类需要实现 McpToolHandlerInterface 或继承 Larmias\Ai\Agent\Tools\Tool。
 */
#[Attribute(Attribute::TARGET_CLASS)]
class McpTool
{
    public function __construct(
        public ?string $name = null,
        public ?string $description = null,
    ) {
    }
}
