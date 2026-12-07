<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Tools;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Contracts\ContainerInterface;
use NeuronAI\Tools\ProviderToolInterface;
use NeuronAI\Tools\ToolInterface;
use NeuronAI\Tools\Toolkits\ToolkitInterface;

use function class_exists;
use function get_debug_type;
use function is_string;
use function sprintf;

/**
 * 把 tools() 中声明的类名解析为工具实例，解析过程走容器，工具因此可以使用构造注入。
 */
class ToolResolver
{
    public function __construct(protected ContainerInterface $container)
    {
    }

    /**
     * @param array<array-key, mixed> $tools
     * @return array<array-key, mixed>
     */
    public function resolve(array $tools): array
    {
        $resolved = [];

        foreach ($tools as $tool) {
            $resolved[] = $this->resolveOne($tool);
        }

        return $resolved;
    }

    public function resolveOne(mixed $tool): ProviderToolInterface|ToolInterface|ToolkitInterface
    {
        if (is_string($tool)) {
            if (! class_exists($tool)) {
                throw new AiException(sprintf('AI tool class [%s] does not exist.', $tool));
            }

            // 工具持有单次调用的输入与结果，每次解析都要新实例
            $tool = $this->container->make($tool, [], true);
        }

        if (! $tool instanceof ToolInterface && ! $tool instanceof ToolkitInterface && ! $tool instanceof ProviderToolInterface) {
            throw new AiException(sprintf(
                'AI tool [%s] must implement %s, %s or %s.',
                get_debug_type($tool),
                ToolInterface::class,
                ToolkitInterface::class,
                ProviderToolInterface::class
            ));
        }

        return $tool;
    }
}
