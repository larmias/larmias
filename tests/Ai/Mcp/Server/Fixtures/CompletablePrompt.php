<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Mcp\Server\Contracts\McpPromptHandlerInterface;
use Larmias\Ai\Mcp\Server\Message\PromptDefinition;
use Larmias\Ai\Mcp\Server\Message\PromptResult;

use function array_map;
use function range;

/**
 * 带参数补全的提示词 fixture。
 */
class CompletablePrompt implements McpPromptHandlerInterface
{
    public function prompts(): array
    {
        return [
            new PromptDefinition(
                'greet',
                'Greet a person.',
                [['name' => 'name', 'description' => 'Person name', 'required' => true]],
                static fn (array $arguments): PromptResult => PromptResult::user('Hello ' . ($arguments['name'] ?? '')),
                static function (string $argument, string $value): array {
                    if ($argument === 'many') {
                        return array_map(static fn (int $i): string => 'item-' . $i, range(1, 150));
                    }

                    return ['Ada', 'Alan', 'Bob'];
                },
            ),
        ];
    }

    public function get(string $name, array $arguments): PromptResult
    {
        return PromptResult::user('Hello ' . ($arguments['name'] ?? ''));
    }
}
