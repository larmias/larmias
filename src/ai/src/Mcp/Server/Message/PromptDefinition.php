<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Message;

use Closure;

/**
 * MCP 提示词定义。
 */
class PromptDefinition
{
    /**
     * @param array<int, array<string, mixed>> $arguments
     * @param Closure(array<string, mixed>):PromptResult $handler
     * @param null|Closure(string, string):array<int, string> $completion 参数补全：参数名、当前输入 => 候选值
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $arguments,
        public readonly Closure $handler,
        public readonly ?Closure $completion = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $prompt = ['name' => $this->name, 'description' => $this->description];

        if ($this->arguments !== []) {
            $prompt['arguments'] = $this->arguments;
        }

        return $prompt;
    }
}
