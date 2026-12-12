<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Registry;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Contracts\McpPromptHandlerInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpPromptRegistryInterface;
use Larmias\Ai\Mcp\Server\Message\PromptDefinition;
use Larmias\Ai\Mcp\Server\Message\PromptResult;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;
use Larmias\Contracts\ContainerInterface;

use function array_key_exists;
use function array_values;
use function class_exists;
use function is_string;
use function preg_match;
use function sprintf;

/**
 * MCP 提示词注册表。
 */
class PromptRegistry implements McpPromptRegistryInterface
{
    /**
     * @var array<string, PromptDefinition>
     */
    protected array $prompts = [];

    public function __construct(protected ContainerInterface $container)
    {
    }

    public function register(PromptDefinition $definition): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $definition->name) !== 1) {
            throw new AiException(sprintf(
                'MCP prompt name [%s] must match [A-Za-z0-9_-]{1,64}.',
                $definition->name
            ));
        }

        if (isset($this->prompts[$definition->name])) {
            throw new AiException(sprintf('MCP prompt [%s] is already registered.', $definition->name));
        }

        $this->prompts[$definition->name] = $definition;
    }

    public function registerClass(string $class): void
    {
        if (! class_exists($class)) {
            throw new AiException(sprintf('MCP prompt class [%s] does not exist.', $class));
        }

        $handler = $this->container->make($class);

        if (! $handler instanceof McpPromptHandlerInterface) {
            throw new AiException(sprintf(
                'MCP prompt class [%s] must implement %s.',
                $class,
                McpPromptHandlerInterface::class
            ));
        }

        foreach ($handler->prompts() as $prompt) {
            $this->register(new PromptDefinition(
                $prompt->name,
                $prompt->description,
                $prompt->arguments,
                fn (array $arguments): PromptResult => $handler->get($prompt->name, $arguments),
                $prompt->completion,
            ));
        }
    }

    public function find(string $name): ?PromptDefinition
    {
        return $this->prompts[$name] ?? null;
    }

    public function all(): array
    {
        return array_values($this->prompts);
    }

    public function get(string $name, array $arguments): PromptResult
    {
        $definition = $this->prompts[$name] ?? null;

        if ($definition === null) {
            throw new AiException(
                sprintf('MCP prompt [%s] is not found.', $name),
                ErrorCode::INVALID_PARAMS
            );
        }

        foreach ($definition->arguments as $argument) {
            $argumentName = $argument['name'] ?? null;

            if (($argument['required'] ?? false) === true && is_string($argumentName) && ! array_key_exists($argumentName, $arguments)) {
                throw new AiException(
                    sprintf('Missing required prompt argument [%s].', $argumentName),
                    ErrorCode::INVALID_PARAMS
                );
            }
        }

        return ($definition->handler)($arguments);
    }
}
