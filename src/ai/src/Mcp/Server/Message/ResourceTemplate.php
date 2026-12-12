<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Message;

use Closure;

/**
 * MCP 资源模板。
 */
class ResourceTemplate
{
    /**
     * @param null|Closure(string, string):array<int, string> $completion 变量补全：变量名、当前输入 => 候选值
     */
    public function __construct(
        public readonly string $uriTemplate,
        public readonly string $name,
        public readonly string $description = '',
        public readonly ?string $mimeType = null,
        public readonly ?Closure $completion = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $template = ['uriTemplate' => $this->uriTemplate, 'name' => $this->name];

        if ($this->description !== '') {
            $template['description'] = $this->description;
        }

        if ($this->mimeType !== null) {
            $template['mimeType'] = $this->mimeType;
        }

        return $template;
    }
}
