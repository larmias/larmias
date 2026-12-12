<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Message;

use Closure;

/**
 * MCP 资源定义。
 */
class ResourceDefinition
{
    /**
     * @param Closure(string):ResourceResult $handler
     */
    public function __construct(
        public readonly string $uri,
        public readonly string $name,
        public readonly string $description = '',
        public readonly ?string $mimeType = null,
        public readonly ?Closure $handler = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $resource = ['uri' => $this->uri, 'name' => $this->name];

        if ($this->description !== '') {
            $resource['description'] = $this->description;
        }

        if ($this->mimeType !== null) {
            $resource['mimeType'] = $this->mimeType;
        }

        return $resource;
    }
}
