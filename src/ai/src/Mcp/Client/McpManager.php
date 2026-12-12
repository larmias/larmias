<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Client;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\Support\CallSequencer;
use Larmias\Ai\Mcp\Contracts\McpManagerInterface;
use Larmias\Client\Runtime;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Sync\LockerInterface;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\MCP\McpClient;
use NeuronAI\MCP\McpTransportInterface;
use NeuronAI\Tools\Toolkits\ToolkitInterface;
use Throwable;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_unique;
use function array_values;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;

/**
 * 按配置装配 MCP 客户端。
 *
 * 配置位于 ai.mcp.client，一个服务对应一条会话：会话与工具包都按 worker 缓存，
 * 常驻内存下不要每次调用重新建连。会话在首次拉取工具列表或调用工具时才创建，
 * stdio 服务的进程管道是阻塞读，只适合 CLI 或独立进程，HTTP 服务则会走框架的协程 HTTP 客户端。
 */
class McpManager implements McpManagerInterface
{
    /**
     * @var array<string, McpClient>
     */
    protected array $clients = [];

    /**
     * @var array<string, McpToolkit>
     */
    protected array $toolkits = [];

    protected ?CallSequencer $sequencer = null;

    public function __construct(
        protected ContainerInterface $container,
        protected ConfigInterface $config,
        protected HttpClientFactory $httpClientFactory,
    ) {
    }

    public function client(string $name): McpClient
    {
        if (isset($this->clients[$name])) {
            return $this->clients[$name];
        }

        // 构造函数会握手建连，必须按服务名加锁，避免并发协程各自创建一条会话
        return $this->sequencer()->run('mcp:client:' . $name, function () use ($name): McpClient {
            if (isset($this->clients[$name])) {
                return $this->clients[$name];
            }

            $settings = $this->settings($name);

            return $this->clients[$name] = new McpClient(
                $settings,
                isset($settings['url']) ? $this->httpClient() : null
            );
        });
    }

    public function toolkit(string $name): ToolkitInterface
    {
        if (isset($this->toolkits[$name])) {
            return $this->toolkits[$name];
        }

        // 只校验配置，不建立连接；连接推迟到首次 tools() 或工具调用
        $this->settings($name);

        // only/exclude/prefix/guidelines 是框架侧装配参数，从原始配置读，不能从透传给 neuron 的那份里取
        $raw = (array) $this->config->get('ai.mcp.servers.' . $name, []);

        $toolkit = new McpToolkit(
            $name,
            fn (): McpClient => $this->client($name),
            $this->sequencer(),
            isset($raw['prefix']) ? (string) $raw['prefix'] : null,
            isset($raw['guidelines']) ? (string) $raw['guidelines'] : null,
            (float) ($raw['cache_ttl'] ?? $this->getConfig('client.cache_ttl', 60)),
            array_key_exists('required', $raw)
                ? (bool) $raw['required']
                : (bool) $this->getConfig('client.required', true),
        );

        if (is_array($raw['only'] ?? null)) {
            $toolkit->only($this->namesOf($raw['only']));
        }

        if (is_array($raw['exclude'] ?? null)) {
            $toolkit->exclude($this->namesOf($raw['exclude']));
        }

        return $this->toolkits[$name] = $toolkit;
    }

    public function toolkits(string $agent): array
    {
        $toolkits = [];

        foreach ($this->names($agent) as $name) {
            $toolkits[] = $this->toolkit($name);
        }

        return $toolkits;
    }

    public function names(?string $agent = null): array
    {
        $servers = (array) $this->config->get('ai.mcp.servers', []);

        if ($agent === null) {
            return array_keys($servers);
        }

        $names = [];

        foreach ((array) $this->config->get('ai.agents.' . $agent . '.mcp', []) as $name) {
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        foreach ($servers as $name => $settings) {
            $agents = is_array($settings) ? (array) ($settings['agents'] ?? []) : [];

            if (in_array($agent, $agents, true) || in_array('*', $agents, true)) {
                $names[] = (string) $name;
            }
        }

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
    }

    public function getConfig(?string $key = null, mixed $default = null): mixed
    {
        return $this->config->get('ai.mcp' . ($key === null ? '' : '.' . $key), $default);
    }

    /**
     * 归一化某个服务的配置：剔除本地装配参数，补齐默认超时。
     *
     * @return array<string, mixed>
     */
    protected function settings(string $name): array
    {
        $settings = (array) $this->config->get('ai.mcp.servers.' . $name, []);

        if ($settings === []) {
            throw new AiException(sprintf('MCP server [%s] is not configured under ai.mcp.servers.', $name));
        }

        // only/exclude/prefix/guidelines/agents/required/cache_ttl 属于框架侧装配参数，透传会让 neuron 困惑
        foreach (['only', 'exclude', 'prefix', 'guidelines', 'agents', 'required', 'cache_ttl'] as $key) {
            unset($settings[$key]);
        }

        $transport = $settings['transport'] ?? null;

        if (! $transport instanceof McpTransportInterface && ! isset($settings['command']) && ! isset($settings['url'])) {
            throw new AiException(sprintf(
                'MCP server [%s] needs a "command" for stdio, a "url" for HTTP or a "transport" instance.',
                $name
            ));
        }

        $settings['timeout'] ??= (float) $this->getConfig('client.timeout', 30);

        return $settings;
    }

    /**
     * 过滤名单只保留非空字符串。
     *
     * @param array<array-key, mixed> $names
     * @return array<int, string>
     */
    protected function namesOf(array $names): array
    {
        $list = [];

        foreach ($names as $name) {
            if (is_string($name) && $name !== '') {
                $list[] = $name;
            }
        }

        return $list;
    }

    /**
     * HTTP 传输优先用框架客户端；非协程环境没有框架客户端时退回 neuron 自带的 curl。
     */
    protected function httpClient(): ?HttpClientInterface
    {
        try {
            return $this->httpClientFactory->make();
        } catch (Throwable $e) {
            // 协程 worker 里退回 curl 会阻塞事件循环，配置或环境问题必须直接暴露
            if (Runtime::isCo()) {
                throw new AiException(
                    'Unable to create the HTTP client required by the MCP server: ' . $e->getMessage(),
                    0,
                    $e
                );
            }

            return null;
        }
    }

    protected function sequencer(): CallSequencer
    {
        return $this->sequencer ??= new CallSequencer($this->locker());
    }

    protected function locker(): ?LockerInterface
    {
        if (! $this->container->has(LockerInterface::class)) {
            return null;
        }

        try {
            $locker = $this->container->get(LockerInterface::class);

            return $locker instanceof LockerInterface ? $locker : null;
        } catch (Throwable) {
            return null;
        }
    }
}
