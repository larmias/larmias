<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Annotation\Handler;

use Larmias\Ai\Mcp\Server\Annotation\McpResource;
use Larmias\Ai\Mcp\Server\Contracts\McpResourceRegistryInterface;
use Larmias\Contracts\Annotation\AnnotationHandlerInterface;

use function is_string;

/**
 * 收集 #[McpResource] 标注的类并注册到资源注册表。
 */
class McpResourceAnnotationHandler implements AnnotationHandlerInterface
{
    /**
     * @var array<int, string>
     */
    protected array $classes = [];

    public function __construct(protected McpResourceRegistryInterface $registry)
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
            && ($param['annotation'] ?? null) === McpResource::class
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
