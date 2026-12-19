<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Adapter;

use Larmias\Ai\Agent\Tools\Tool;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Contracts\McpToolHandlerInterface;
use Larmias\Contracts\ContainerInterface;

/**
 * 把 Larmias AI Tool 适配为 MCP Server 工具。
 *
 * AI Tool 的 inputs / result 是有状态的，每次调用都必须新建实例。
 */
class AiToolAdapter implements McpToolHandlerInterface
{
    /**
     * @var null|array{name: string, description: string, schema: array<string, mixed>}
     */
    protected ?array $metadata = null;

    public function __construct(
        protected string $class,
        protected ContainerInterface $container,
    ) {
    }

    public function name(): string
    {
        return $this->metadata()['name'];
    }

    public function description(): string
    {
        return $this->metadata()['description'];
    }

    public function schema(): array
    {
        return $this->metadata()['schema'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function handle(array $arguments): mixed
    {
        $tool = $this->prototype();
        $tool->setInputs($arguments);
        $tool->execute();

        return $tool->getResult();
    }

    /**
     * @return array{name: string, description: string, schema: array<string, mixed>}
     */
    protected function metadata(): array
    {
        if ($this->metadata !== null) {
            return $this->metadata;
        }

        $tool = $this->prototype();
        $properties = [];
        $required = [];

        foreach ($tool->getProperties() as $property) {
            $properties[$property->getName()] = $property->getJsonSchema();

            if ($property->isRequired()) {
                $required[] = $property->getName();
            }
        }

        $schema = ['type' => 'object', 'properties' => $properties];

        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $this->metadata = [
            'name' => $tool->getName(),
            'description' => $tool->getDescription() ?? '',
            'schema' => $schema,
        ];
    }

    /**
     * @throws AiException
     */
    protected function prototype(): Tool
    {
        // 容器默认会缓存 make() 的结果；工具带有单次调用的 inputs / result，必须强制新建
        $tool = $this->container->make($this->class, [], true);

        if (! $tool instanceof Tool) {
            throw new AiException(
                'MCP AI tool [' . $this->class . '] must extend ' . Tool::class . '.'
            );
        }

        return $tool;
    }
}
