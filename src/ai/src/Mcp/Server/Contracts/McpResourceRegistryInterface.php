<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

use Closure;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Message\ResourceDefinition;
use Larmias\Ai\Mcp\Server\Message\ResourceResult;
use Larmias\Ai\Mcp\Server\Message\ResourceTemplate;

/**
 * MCP 资源注册表。
 */
interface McpResourceRegistryInterface
{
    public function registerDefinition(ResourceDefinition $definition): void;

    /**
     * 注册资源模板；带上读取回调后，匹配该模板的 URI 也能被 resources/read 读取。
     *
     * @param null|Closure(string): ResourceResult $handler
     */
    public function registerTemplate(ResourceTemplate $template, ?Closure $handler = null): void;

    /**
     * 注册一个实现 McpResourceHandlerInterface 的类。
     */
    public function registerClass(string $class): void;

    /**
     * @return array<int, ResourceDefinition>
     */
    public function all(): array;

    /**
     * @return array<int, ResourceTemplate>
     */
    public function templates(): array;

    /**
     * 按 uriTemplate 精确查找模板。
     */
    public function template(string $uriTemplate): ?ResourceTemplate;

    /**
     * 静态资源或模板能覆盖该 URI 时返回 true。
     */
    public function has(string $uri): bool;

    /**
     * @throws AiException
     */
    public function read(string $uri): ResourceResult;
}
