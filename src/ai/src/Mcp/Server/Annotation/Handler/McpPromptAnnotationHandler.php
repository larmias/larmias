<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Annotation\Handler;

use Larmias\Ai\Mcp\Server\Annotation\McpPrompt;
use Larmias\Ai\Mcp\Server\Contracts\McpPromptRegistryInterface;
use Larmias\Contracts\Annotation\AnnotationHandlerInterface;

use function is_string;

/**
 * 收集 #[McpPrompt] 标注的类并注册到提示词注册表。
 */
class McpPromptAnnotationHandler implements AnnotationHandlerInterface
{
    /**
     * @var array<int, string>
     */
    protected array $classes = [];

    public function __construct(protected McpPromptRegistryInterface $registry)
    {
    }

    /**
     * @param array<string, mixed> $param
     */
    public function collect(array $param): void
    {
        $class = $param['class'] ?? null;

        if (
            ($param['type'] ?? null) === 'class'
            && ($param['annotation'] ?? null) === McpPrompt::class
            && is_string($class)
        ) {
            $this->classes[] = $class;
        }
    }

    public function handle(): void
    {
        foreach ($this->classes as $class) {
            $this->registry->registerClass($class);
        }

        $this->classes = [];
    }
}
