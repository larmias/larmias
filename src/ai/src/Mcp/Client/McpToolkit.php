<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Client;

use Closure;
use JsonException;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Client\Support\CallSequencer;
use Larmias\Ai\Mcp\Client\Tool\McpTool;
use NeuronAI\MCP\McpClient;
use NeuronAI\MCP\McpException;
use NeuronAI\Tools\ToolInterface;
use NeuronAI\Tools\Toolkits\ToolkitInterface;

use function array_merge;
use function array_values;
use function in_array;
use function is_array;
use function is_string;
use function md5;
use function microtime;
use function preg_match;
use function preg_replace;
use function sprintf;
use function strlen;
use function substr;

/**
 * 把一个 MCP 服务暴露的工具包成 neuron 工具包，供 Agent 挂载。
 *
 * 与 neuron 自带的 McpConnector 相比，这里按工具名过滤（不是类名）、归一化名称前缀，
 * 并把 tools/list 结果按 TTL 缓存后每次新建工具实例，因此同一个工具包可以被多个 Agent 安全共享。
 * 客户端在真正需要拉取工具列表或调用工具时才建连。
 */
class McpToolkit implements ToolkitInterface
{
    /**
     * 只暴露这些工具，为空表示不过滤。
     *
     * @var array<int, string>
     */
    protected array $only = [];

    /**
     * @var array<int, string>
     */
    protected array $exclude = [];

    /**
     * @var array<string, callable>
     */
    protected array $with = [];

    /**
     * @var array<int, ToolInterface>
     */
    protected array $added = [];

    /**
     * 客户端实例或延迟创建回调，首次使用时解析。
     *
     * @var Closure():McpClient|McpClient
     */
    protected Closure|McpClient $client;

    /**
     * @var null|array<int, array<string, mixed>>
     */
    protected ?array $cachedItems = null;

    protected ?float $cachedAt = null;

    /**
     * @param Closure():McpClient|McpClient $client 客户端实例或延迟创建回调
     */
    public function __construct(
        protected string $name,
        Closure|McpClient $client,
        protected CallSequencer $sequencer,
        protected ?string $prefix = null,
        protected ?string $guidelines = null,
        protected float $cacheTtl = 60.0,
        protected bool $required = true,
    ) {
        $this->client = $client;
    }

    public function guidelines(): ?string
    {
        return $this->guidelines;
    }

    /**
     * @return array<int, ToolInterface>
     * @throws AiException
     */
    public function tools(): array
    {
        $tools = [];
        $names = [];

        foreach ($this->items() as $item) {
            $remote = is_array($item) && isset($item['name']) ? (string) $item['name'] : '';

            if ($remote === '' || ! $this->accept($remote)) {
                continue;
            }

            $name = $this->toolName($remote);

            if (isset($names[$name])) {
                throw new AiException(sprintf(
                    'MCP server [%s] exposes more than one tool named [%s] after normalization.',
                    $this->name,
                    $name
                ));
            }

            $names[$name] = true;

            $tool = new McpTool(
                fn (): McpClient => $this->client(),
                $this->sequencer,
                $this->name,
                $item,
                $name,
                isset($item['description']) && is_string($item['description']) ? $item['description'] : null,
                is_array($item['annotations'] ?? null) ? $item['annotations'] : [],
                $this->required,
            );

            $tools[] = isset($this->with[$remote]) ? ($this->with[$remote]($tool) ?? $tool) : $tool;
        }

        foreach ($this->added as $tool) {
            $name = $tool->getName();

            if (isset($names[$name])) {
                throw new AiException(sprintf(
                    'MCP server [%s] adds a local tool [%s] that collides with a remote tool.',
                    $this->name,
                    $name
                ));
            }

            $names[$name] = true;
            $tools[] = $tool;
        }

        return $tools;
    }

    /**
     * 按远端工具名排除（接口签名里的 $classes 在 MCP 语境下是工具名）。
     *
     * @param array<int, string> $classes
     */
    public function exclude(array $classes): ToolkitInterface
    {
        $this->exclude = array_values($classes);

        return $this;
    }

    /**
     * 只暴露指定的远端工具名。
     *
     * @param array<int, string> $classes
     */
    public function only(array $classes): ToolkitInterface
    {
        $this->only = array_values($classes);

        return $this;
    }

    /**
     * 赋给指定远端工具名的回调：可就地修改工具，也可返回替代实例。
     *
     * @param string $class 远端工具名
     */
    public function with(string $class, callable $callback): ToolkitInterface
    {
        $this->with[$class] = $callback;

        return $this;
    }

    public function add(ToolInterface ...$tools): ToolkitInterface
    {
        $this->added = array_merge($this->added, array_values($tools));

        return $this;
    }

    /**
     * 是否暴露该远端工具。
     */
    protected function accept(string $name): bool
    {
        if (in_array($name, $this->exclude, true)) {
            return false;
        }

        return $this->only === [] || in_array($name, $this->only, true);
    }

    /**
     * 拉取远端工具描述，按 TTL 复用；可选服务失败时退化为空列表。
     *
     * @return array<int, array<string, mixed>>
     * @throws AiException
     */
    protected function items(): array
    {
        if (
            $this->cacheTtl > 0.0
            && $this->cachedItems !== null
            && $this->cachedAt !== null
            && microtime(true) - $this->cachedAt < $this->cacheTtl
        ) {
            return $this->cachedItems;
        }

        try {
            $client = $this->client();
            $items = $this->sequencer->run($this->name, static fn (): array => $client->listTools());
        } catch (JsonException|McpException $e) {
            if ($this->required) {
                throw new AiException(
                    sprintf('MCP server [%s] tools/list failed: %s', $this->name, $e->getMessage()),
                    0,
                    $e
                );
            }

            // 可选服务失败同样缓存一段时间，避免每个执行段都重连一次
            if ($this->cacheTtl > 0.0) {
                $this->cachedItems = [];
                $this->cachedAt = microtime(true);
            }

            return [];
        }

        if ($this->cacheTtl > 0.0) {
            $this->cachedItems = $items;
            $this->cachedAt = microtime(true);
        }

        return $items;
    }

    protected function client(): McpClient
    {
        $client = $this->client;

        if ($client instanceof Closure) {
            $client = $this->client = $client();
        }

        return $client;
    }

    /**
     * 把远端工具名归一化为提供方接受的函数名：只保留字母、数字、下划线和短横，
     * 数字开头补下划线，超过 64 字节时截断并追加摘要，避免重名。
     */
    protected function toolName(string $remote): string
    {
        $name = ($this->prefix ?? '') . $remote;
        $name = (string) preg_replace('/[^A-Za-z0-9_-]/', '_', $name);

        if ($name === '') {
            return 'tool';
        }

        if (preg_match('/^[A-Za-z_]/', $name) !== 1) {
            $name = '_' . $name;
        }

        if (strlen($name) > 64) {
            $name = substr($name, 0, 55) . '_' . substr(md5($name), 0, 8);
        }

        return $name;
    }
}
