<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Registry;

use Larmias\Ai\Agent\Tools\Tool;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Adapter\AiToolAdapter;
use Larmias\Ai\Mcp\Server\Contracts\McpToolHandlerInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpToolRegistryInterface;
use Larmias\Ai\Mcp\Server\Contracts\OutputSchemaAwareInterface;
use Larmias\Ai\Mcp\Server\Message\ToolDefinition;
use Larmias\Contracts\ContainerInterface;

use function array_values;
use function class_exists;
use function is_subclass_of;
use function preg_match;
use function sprintf;

/**
 * MCP Server 工具注册表：原生 ToolHandler 与 Larmias AI Tool 都注册到这里。
 */
class ToolRegistry implements McpToolRegistryInterface
{
    /**
     * @var array<string, ToolDefinition>
     */
    protected array $tools = [];

    public function __construct(protected ContainerInterface $container)
    {
    }

    public function register(ToolDefinition $definition): void
    {
        $this->assertName($definition->name);

        if (isset($this->tools[$definition->name])) {
            throw new AiException(sprintf('MCP tool [%s] is already registered.', $definition->name));
        }

        $this->tools[$definition->name] = $definition;
    }

    public function registerClass(string $class, ?string $name = null, ?string $description = null): void
    {
        if (! class_exists($class)) {
            throw new AiException(sprintf('MCP tool class [%s] does not exist.', $class));
        }

        if (is_subclass_of($class, McpToolHandlerInterface::class)) {
            $handler = $this->container->make($class);

            if (! $handler instanceof McpToolHandlerInterface) {
                throw new AiException(sprintf('MCP tool [%s] cannot be resolved.', $class));
            }

            $this->register(new ToolDefinition(
                $name ?? $handler->name(),
                $description ?? $handler->description(),
                $handler->schema(),
                fn (array $arguments): mixed => $handler->handle($arguments),
                [],
                $handler,
                $handler instanceof OutputSchemaAwareInterface ? $handler->outputSchema() : [],
            ));

            return;
        }

        if (is_subclass_of($class, Tool::class)) {
            $adapter = new AiToolAdapter($class, $this->container);

            $this->register(new ToolDefinition(
                $name ?? $adapter->name(),
                $description ?? $adapter->description(),
                $adapter->schema(),
                fn (array $arguments): mixed => $adapter->handle($arguments),
            ));

            return;
        }

        throw new AiException(sprintf(
            'MCP tool [%s] must implement %s or extend %s.',
            $class,
            McpToolHandlerInterface::class,
            Tool::class
        ));
    }

    public function all(): array
    {
        return array_values($this->tools);
    }

    public function find(string $name): ?ToolDefinition
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * @throws AiException
     */
    protected function assertName(string $name): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name) !== 1) {
            throw new AiException(sprintf(
                'MCP tool name [%s] must match [A-Za-z0-9_-]{1,64}.',
                $name
            ));
        }
    }
}
