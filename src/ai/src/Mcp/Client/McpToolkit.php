<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Client;

use Closure;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Client\Support\CallSequencer;
use Larmias\Ai\Mcp\Client\Support\McpClientAdapter;
use Larmias\Ai\Mcp\Client\Support\McpObserver;
use Larmias\Ai\Mcp\Client\Tool\McpTool;
use NeuronAI\MCP\McpClient;
use NeuronAI\Tools\ToolInterface;
use NeuronAI\Tools\Toolkits\ToolkitInterface;
use Throwable;

use function array_key_exists;
use function array_merge;
use function array_values;
use function implode;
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
 * 客户端在真正需要拉取工具列表或调用工具时才建连；add() 的本地工具每次返回克隆，
 * 避免并发 Agent 共用同一份输入与结果状态。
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

    protected bool $approveAll = false;

    /**
     * 未声明注解的远端工具是否默认自动批准（不要求审批）.
     */
    protected bool $autoApprove = false;

    /**
     * @var array<int, string>
     */
    protected array $approveNames = [];

    /**
     * 客户端实例或延迟创建回调，首次使用时解析。
     *
     * @var Closure():McpClient|McpClient
     */
    protected Closure|McpClient $clientSource;

    protected ?McpClient $client = null;

    /**
     * @var null|array<int, array<string, mixed>>
     */
    protected ?array $cachedItems = null;

    protected ?float $cachedAt = null;

    /**
     * 写入缓存时远端工具列表的版本，用于 tools/list_changed 失效。
     */
    protected ?int $cachedVersion = null;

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
        protected ?McpObserver $observer = null,
    ) {
        $this->clientSource = $client;
    }

    /**
     * 丢弃已解析的客户端与工具列表缓存，下次访问重新建连。
     */
    public function reset(): void
    {
        $this->client = null;
        $this->cachedItems = null;
        $this->cachedAt = null;
        $this->cachedVersion = null;
    }

    /**
     * 用法说明：配置的 guidelines 在前，服务端 initialize.instructions 在后。
     *
     * 只读取已解析客户端的说明，不会为了拿 instructions 而建立连接。
     */
    public function guidelines(): ?string
    {
        $parts = [];

        if ($this->guidelines !== null && $this->guidelines !== '') {
            $parts[] = $this->guidelines;
        }

        $client = $this->client;

        if ($client instanceof McpClientAdapter && $client->instructions() !== null) {
            $parts[] = $client->instructions();
        }

        return $parts === [] ? null : implode("\n\n", $parts);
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

            $annotations = is_array($item['annotations'] ?? null) ? $item['annotations'] : [];

            $tool = new McpTool(
                fn (): McpClient => $this->client(),
                $this->sequencer,
                $this->name,
                $item,
                $name,
                isset($item['description']) && is_string($item['description']) ? $item['description'] : null,
                $annotations,
                $this->observer,
            );

            // 显式审批配置优先；未配置时按协议注解自动审批，with() 回调仍可覆盖
            // 协议默认 destructiveHint 为 true、readOnlyHint 为 false：没声明注解的工具按「可能破坏」处理，
            // 但 auto_approve 开启时未声明注解的工具不再默认要求审批
            $hasHint = array_key_exists('readOnlyHint', $annotations) || array_key_exists('destructiveHint', $annotations);
            $destructive = ($annotations['readOnlyHint'] ?? false) !== true
                && ($annotations['destructiveHint'] ?? true) === true;

            if (
                $this->approveAll
                || in_array($remote, $this->approveNames, true)
                || ($destructive && ($hasHint || ! $this->autoApprove))
            ) {
                $tool->requireApproval();
            }

            $tools[] = isset($this->with[$remote]) ? ($this->with[$remote]($tool) ?? $tool) : $tool;
        }

        foreach ($this->added as $tool) {
            // 本地工具实例可能被多个并发 Agent 复用，每次返回克隆，隔离输入与结果状态
            $tool = clone $tool;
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

    /**
     * 所有远端工具都要求审批；added 的本地工具不受影响。
     */
    public function approveAll(bool $approve = true): ToolkitInterface
    {
        $this->approveAll = $approve;

        return $this;
    }

    /**
     * 未声明注解的远端工具是否默认自动批准（不要求审批）.
     */
    public function autoApprove(bool $approve = true): ToolkitInterface
    {
        $this->autoApprove = $approve;

        return $this;
    }

    /**
     * 指定的远端工具要求审批。
     *
     * @param array<int, string> $names
     */
    public function approve(array $names): ToolkitInterface
    {
        $this->approveNames = array_values($names);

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
        $version = $this->remoteToolsVersion();

        if (
            $this->cacheTtl > 0.0
            && $this->cachedItems !== null
            && $this->cachedAt !== null
            && microtime(true) - $this->cachedAt < $this->cacheTtl
            // 收到 tools/list_changed 后版本变化，缓存立即失效
            && ($version === null || $version === $this->cachedVersion)
        ) {
            return $this->cachedItems;
        }

        try {
            $client = $this->client();
        } catch (Throwable $e) {
            // 配置/环境错误（如缺失协程锁）必须暴露，其余照常走必需/可选语义
            if ($e instanceof AiException) {
                throw $e;
            }

            return $this->failed($e);
        }

        try {
            $items = $this->sequencer->run($this->name, static fn (): array => $client->listTools());
        } catch (Throwable $e) {
            if ($e instanceof AiException) {
                throw $e;
            }

            $this->observer?->server($this->name, false, $e);

            return $this->failed($e);
        }

        if ($this->cacheTtl > 0.0) {
            $this->cachedItems = $items;
            $this->cachedAt = microtime(true);
            // 记拉取前的版本：拉取过程中到达的 list_changed 已经体现在这份列表里，不能再让缓存失效；
            // 拉取前客户端还没解析出来时退回拉取后的版本
            $this->cachedVersion = $version ?? $this->remoteToolsVersion();
        }

        return $items;
    }

    /**
     * 已解析客户端的工具列表版本；未建连或非适配器客户端返回 null。
     */
    protected function remoteToolsVersion(): ?int
    {
        // 只用已解析的实例，避免为了读版本而建连
        $client = $this->client;

        return $client instanceof McpClientAdapter ? $client->toolsVersion() : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     * @throws AiException
     */
    protected function failed(Throwable $e): array
    {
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
            // 与成功路径一致记录版本：已建连客户端的版本不是 null，漏写会让空缓存永远不命中
            $this->cachedVersion = $this->remoteToolsVersion();
        }

        return [];
    }

    protected function client(): McpClient
    {
        if ($this->client === null) {
            $source = $this->clientSource;
            $this->client = $source instanceof Closure ? $source() : $source;
        }

        return $this->client;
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
