<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Contracts\McpPromptHandlerInterface;
use Larmias\Ai\Mcp\Server\Message\PromptDefinition;
use Larmias\Ai\Mcp\Server\Message\PromptResult;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;

class GreetPrompt implements McpPromptHandlerInterface
{
    public function prompts(): array
    {
        return [
            new PromptDefinition(
                'greet',
                'Greet a person.',
                [['name' => 'name', 'description' => 'Person name', 'required' => true]],
                static fn (array $arguments): PromptResult => PromptResult::user('Hello ' . ($arguments['name'] ?? ''))
            ),
        ];
    }

    public function get(string $name, array $arguments): PromptResult
    {
        if ($name !== 'greet') {
            throw new AiException('Prompt not found.', ErrorCode::INVALID_PARAMS);
        }

        return PromptResult::user('Hello ' . ($arguments['name'] ?? ''));
    }
}
