<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Registry;

use Closure;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Contracts\McpResourceHandlerInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpResourceRegistryInterface;
use Larmias\Ai\Mcp\Server\Message\ResourceDefinition;
use Larmias\Ai\Mcp\Server\Message\ResourceResult;
use Larmias\Ai\Mcp\Server\Message\ResourceTemplate;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;
use Larmias\Contracts\ContainerInterface;

use function array_values;
use function class_exists;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

use const PREG_OFFSET_CAPTURE;

/**
 * MCP 资源注册表。
 *
 * 静态资源按 URI 精确匹配；未命中时按注册顺序尝试资源模板（RFC 6570 的 {var} 与 {+var}）。
 */
class ResourceRegistry implements McpResourceRegistryInterface
{
    /**
     * @var array<string, ResourceDefinition>
     */
    protected array $resources = [];

    /**
     * uriTemplate => 模板、读取回调与编译后的匹配正则。
     *
     * @var array<string, array{template: ResourceTemplate, handler: null|Closure(string): ResourceResult, pattern: null|string}>
     */
    protected array $templates = [];

    public function __construct(protected ContainerInterface $container)
    {
    }

    public function registerDefinition(ResourceDefinition $definition): void
    {
        $uri = trim($definition->uri);

        if ($uri === '') {
            throw new AiException('MCP resource uri cannot be empty.');
        }

        if (isset($this->resources[$uri])) {
            throw new AiException(sprintf('MCP resource [%s] is already registered.', $uri));
        }

        $this->resources[$uri] = $definition;
    }

    public function registerTemplate(ResourceTemplate $template, ?Closure $handler = null): void
    {
        $key = trim($template->uriTemplate);

        if ($key === '') {
            throw new AiException('MCP resource template uriTemplate cannot be empty.');
        }

        if (isset($this->templates[$key])) {
            throw new AiException(sprintf('MCP resource template [%s] is already registered.', $key));
        }

        $this->templates[$key] = [
            'template' => $template,
            'handler' => $handler,
            'pattern' => $this->compilePattern($key),
        ];
    }

    public function registerClass(string $class): void
    {
        if (! class_exists($class)) {
            throw new AiException(sprintf('MCP resource class [%s] does not exist.', $class));
        }

        $handler = $this->container->make($class);

        if (! $handler instanceof McpResourceHandlerInterface) {
            throw new AiException(sprintf(
                'MCP resource class [%s] must implement %s.',
                $class,
                McpResourceHandlerInterface::class
            ));
        }

        foreach ($handler->resources() as $resource) {
            $this->registerDefinition(new ResourceDefinition(
                $resource->uri,
                $resource->name,
                $resource->description,
                $resource->mimeType,
                fn (string $uri): ResourceResult => $handler->read($uri),
            ));
        }

        foreach ($handler->templates() as $template) {
            $this->registerTemplate(
                $template,
                fn (string $uri): ResourceResult => $handler->read($uri)
            );
        }
    }

    public function all(): array
    {
        return array_values($this->resources);
    }

    public function templates(): array
    {
        $templates = [];

        foreach ($this->templates as $entry) {
            $templates[] = $entry['template'];
        }

        return $templates;
    }

    public function template(string $uriTemplate): ?ResourceTemplate
    {
        return ($this->templates[trim($uriTemplate)] ?? null)['template'] ?? null;
    }

    /**
     * 静态资源或模板能覆盖该 URI 时返回 true，不执行读取回调。
     */
    public function has(string $uri): bool
    {
        $uri = trim($uri);

        if (isset($this->resources[$uri])) {
            return true;
        }

        return $this->matchTemplate($uri) !== null;
    }

    public function read(string $uri): ResourceResult
    {
        $uri = trim($uri);
        $definition = $this->resources[$uri] ?? null;

        if ($definition !== null && $definition->handler !== null) {
            return ($definition->handler)($uri);
        }

        $handler = $this->matchTemplate($uri);

        if ($handler !== null) {
            return $handler($uri);
        }

        throw new AiException(
            sprintf('MCP resource [%s] is not found.', $uri),
            ErrorCode::RESOURCE_NOT_FOUND
        );
    }

    /**
     * 按注册顺序找出第一个匹配的模板读取回调。
     *
     * @return null|Closure(string): ResourceResult
     */
    protected function matchTemplate(string $uri): ?Closure
    {
        foreach ($this->templates as $entry) {
            if ($entry['handler'] === null || $entry['pattern'] === null) {
                continue;
            }

            if (preg_match($entry['pattern'], $uri) === 1) {
                return $entry['handler'];
            }
        }

        return null;
    }

    /**
     * 把 URI 模板编译成正则：字面部分转义，{var} 匹配单段，{+var} 匹配跨段。
     *
     * 不支持 RFC 6570 的 {?var}、{&var}、{/var} 等操作符，这类模板不参与读取匹配。
     */
    protected function compilePattern(string $uriTemplate): ?string
    {
        $pattern = '';
        $offset = 0;

        preg_match_all('/\{([^}]*)\}/', $uriTemplate, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as $index => $placeholder) {
            $token = $placeholder[0];
            $position = (int) $placeholder[1];
            $name = (string) $matches[1][$index][0];

            if ($name !== '' && str_contains('?&/;.#', $name[0])) {
                return null;
            }

            $pattern .= preg_quote(substr($uriTemplate, $offset, $position - $offset), '#');
            $pattern .= str_starts_with($name, '+') ? '.+' : '[^/]+';
            $offset = $position + strlen($token);
        }

        $pattern .= preg_quote(substr($uriTemplate, $offset), '#');

        return '#^' . $pattern . '$#';
    }
}
