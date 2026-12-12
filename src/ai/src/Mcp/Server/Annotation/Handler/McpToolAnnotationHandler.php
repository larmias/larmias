<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Annotation\Handler;

use Larmias\Ai\Mcp\Server\Annotation\McpTool;
use Larmias\Ai\Mcp\Server\Contracts\McpToolRegistryInterface;
use Larmias\Contracts\Annotation\AnnotationHandlerInterface;

use function is_string;

/**
 * 收集 #[McpTool] 标注的类并注册到工具注册表。
 */
class McpToolAnnotationHandler implements AnnotationHandlerInterface
{
    /**
     * @var array<string, McpTool>
     */
    protected array $tools = [];

    public function __construct(protected McpToolRegistryInterface $registry)
    {
    }

    /**
     * @param array<string, mixed> $param
     */
    public function collect(array $param): void
    {
        if (($param['type'] ?? null) !== 'class' || ($param['annotation'] ?? null) !== McpTool::class) {
            return;
        }

        $class = $param['class'] ?? null;
        $annotation = $param['value'][0] ?? null;

        if (is_string($class) && $annotation instanceof McpTool) {
            $this->tools[$class] = $annotation;
        }
    }

    public function handle(): void
    {
        foreach ($this->tools as $class => $annotation) {
            $this->registry->registerClass($class, $annotation->name, $annotation->description);
        }

        $this->tools = [];
    }
}
