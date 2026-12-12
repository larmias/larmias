<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Message;

use Closure;
use Larmias\Ai\Mcp\Server\Contracts\McpToolHandlerInterface;

/**
 * MCP Server 对外暴露的一条工具定义。
 */
class ToolDefinition
{
    /**
     * @param array<string, mixed> $schema
     * @param Closure(array<string, mixed>):mixed $handler
     * @param array<string, mixed> $annotations
     * @param array<string, mixed> $outputSchema
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $schema,
        public readonly Closure $handler,
        public readonly array $annotations = [],
        public readonly ?McpToolHandlerInterface $source = null,
        public readonly array $outputSchema = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $tool = [
            'name' => $this->name,
            'description' => $this->description,
            'inputSchema' => $this->schema,
        ];

        if ($this->outputSchema !== []) {
            $tool['outputSchema'] = $this->outputSchema;
        }

        if ($this->annotations !== []) {
            $tool['annotations'] = $this->annotations;
        }

        return $tool;
    }
}
