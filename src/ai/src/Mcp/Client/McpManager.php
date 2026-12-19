<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Client;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\Support\CallSequencer;
use Larmias\Ai\Mcp\Client\Support\McpClientAdapter;
use Larmias\Ai\Mcp\Client\Support\McpObserver;
use Larmias\Ai\Mcp\Contracts\McpManagerInterface;
use Larmias\Ai\Support\AgentAlias;
use Larmias\Client\Runtime;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Sync\LockerInterface;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\MCP\McpClient;
use NeuronAI\MCP\McpTransportInterface;
use NeuronAI\Tools\ToolInterface;
use NeuronAI\Tools\Toolkits\ToolkitInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_replace;
use function array_unique;
use function array_values;
use function get_debug_type;
use function in_array;
use function is_array;
use function is_callable;
use function is_string;
use function json_encode;
use function ksort;
use function md5;
use function register_shutdown_function;
use function sprintf;

use const JSON_THROW_ON_ERROR;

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
     * Agent 级 mcp 映射里允许覆盖的键；连接参数只能由服务配置决定。
     */
    protected const AGENT_MCP_OPTIONS = ['only', 'exclude', 'prefix', 'guidelines', 'required', 'cache_ttl', 'auto_approve'];

    /**
     * @var array<string, McpClientAdapter>
     */
    protected array $clients = [];

    /**
     * 服务名 => 配置签名 => 工具包。无 Agent 覆盖时签名为 default。
     *
     * @var array<string, array<string, McpToolkit>>
     */
    protected array $toolkits = [];

    protected ?CallSequencer $sequencer = null;

    protected ?McpObserver $observer = null;

    protected bool $shutdownRegistered = false;

    /**
     * 服务名 => roots/list 返回的工作区。
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    protected array $roots = [];

    /**
     * 服务名 => 服务端反向请求处理器。
     *
     * @var array<string, array<string, callable>>
     */
    protected array $clientRequests = [];

    public function __construct(
        protected ContainerInterface $container,
        protected ConfigInterface $config,
        protected HttpClientFactory $httpClientFactory,
    ) {
    }

    /**
     * 取内部客户端实例，仅用于观察（如读取 capabilities / serverInfo）。
     *
     * 直接调用会绕过会话锁与请求串行化；业务调用请使用 toolkit() / toolkits() 装配工具，
     * 或使用 readResource() / getPrompt() / instructions() / healthCheck() 等管理器方法。
     */
    public function client(string $name): McpClient
    {
        return $this->adapter($name);
    }

    public function toolkit(string $name): ToolkitInterface
    {
        if (! isset($this->toolkits[$name]['default'])) {
            $this->toolkits[$name]['default'] = $this->buildToolkit($name, []);
        }

        return $this->toolkits[$name]['default'];
    }

    public function toolkits(string $agent): array
    {
        $agent = AgentAlias::resolve($this->config, $agent);
        [, $overrides] = $this->agentMcp($agent);

        $toolkits = [];

        foreach ($this->names($agent) as $name) {
            $options = $overrides[$name] ?? [];
            $signature = $options === [] ? 'default' : md5(json_encode($this->sortKeys($options), JSON_THROW_ON_ERROR));

            if (! isset($this->toolkits[$name][$signature])) {
                $this->toolkits[$name][$signature] = $this->buildToolkit($name, $options);
            }

            $toolkits[] = $this->toolkits[$name][$signature];
        }

        return $toolkits;
    }

    public function names(?string $agent = null): array
    {
        $servers = (array) $this->config->get('ai.mcp.servers', []);

        if ($agent === null) {
            return array_keys($servers);
        }

        $agent = AgentAlias::resolve($this->config, $agent);
        [$declared] = $this->agentMcp($agent);
        $names = $declared;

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

    public function disconnect(?string $name = null): void
    {
        $servers = $name === null ? array_keys($this->clients) : [$name];

        foreach ($servers as $server) {
            if (! isset($this->clients[$server])) {
                continue;
            }

            unset($this->clients[$server]);

            if (isset($this->toolkits[$server])) {
                foreach ($this->toolkits[$server] as $toolkit) {
                    $toolkit->reset();
                }
            }

            $this->observer()->server($server, false);
        }
    }

    public function refresh(?string $name = null): void
    {
        $servers = $name === null ? $this->names() : [$name];

        foreach ($servers as $server) {
            if (! isset($this->clients[$server]) && ! isset($this->toolkits[$server])) {
                continue;
            }

            // 已交付给 Agent 的工具包也要清掉缓存，否则它们继续用旧会话与旧工具列表
            foreach ($this->toolkits[$server] ?? [] as $toolkit) {
                $toolkit->reset();
            }

            unset($this->clients[$server], $this->toolkits[$server]);
            $this->observer()->server($server, false);
        }
    }

    public function healthCheck(?string $name = null): array
    {
        $results = [];
        $servers = $name === null ? $this->names() : [$name];

        foreach ($servers as $server) {
            try {
                $client = $this->client($server);

                // 直接请求 tools/list，绕过工具包的 TTL 缓存，确认会话真实可用；
                // 必须与工具包共用同一把会话锁，否则会与在途请求交错导致响应错配
                $this->sequencer()->run($server, static fn (): array => $client->listTools());
                $results[$server] = true;
            } catch (Throwable $e) {
                $this->observer()->server($server, false, $e);
                $results[$server] = false;
            }
        }

        return $results;
    }

    /**
     * 设置该服务可访问的工作区，服务端调用 roots/list 时返回。
     *
     * 会话已建立时只能更新返回值：roots 能力必须在 initialize 前声明。
     *
     * @param array<int, array<string, mixed>> $roots
     * @throws AiException
     */
    public function setRoots(string $name, array $roots): void
    {
        $this->settings($name);
        $this->roots[$name] = $roots;

        if (isset($this->clients[$name])) {
            $this->clients[$name]->setRoots($roots);
        }
    }

    /**
     * 注册服务端反向请求的处理器，例如 sampling/createMessage、elicitation/create。
     *
     * 会话已建立时只能补处理逻辑：能力声明在 initialize 时已经发出。
     *
     * @param callable(array<string, mixed>): array<string, mixed> $handler
     * @throws AiException
     */
    public function onClientRequest(string $name, string $method, callable $handler): void
    {
        $this->settings($name);
        $this->clientRequests[$name][$method] = $handler;

        if (isset($this->clients[$name])) {
            $this->clients[$name]->onServerRequest($method, $handler);
        }
    }

    /**
     * 服务端 initialize 时下发的用法说明；读取会确保会话已建立。
     */
    public function instructions(string $name): ?string
    {
        return $this->adapter($name)->instructions();
    }

    /**
     * 取消某个服务当前在途的请求。
     *
     * 取消只是向服务端发送 notifications/cancelled，调用方仍需等待原请求返回。
     * 服务尚未建连、没有在途请求或传输不支持并发写时返回 false。
     */
    public function cancel(string $name, ?int $requestId = null): bool
    {
        return isset($this->clients[$name]) && $this->clients[$name]->cancel($requestId);
    }

    /**
     * 某个服务声明的资源列表，自动跟随 nextCursor 翻页。
     *
     * @return array<int, array<string, mixed>>
     * @throws AiException
     */
    public function resources(string $name): array
    {
        return $this->fetchList($name, 'resources/list', 'resources');
    }

    /**
     * 某个服务声明的资源模板列表，自动翻页。
     *
     * @return array<int, array<string, mixed>>
     * @throws AiException
     */
    public function resourceTemplates(string $name): array
    {
        return $this->fetchList($name, 'resources/templates/list', 'resourceTemplates');
    }

    /**
     * 读取一个资源，返回 contents 列表。
     *
     * @return array<int, array<string, mixed>>
     * @throws AiException
     */
    public function readResource(string $name, string $uri): array
    {
        $result = $this->request($name, 'resources/read', ['uri' => $uri]);
        $contents = $result['contents'] ?? null;

        return is_array($contents) ? array_values(array_filter($contents, is_array(...))) : [];
    }

    /**
     * 某个服务声明的提示词列表，自动翻页。
     *
     * @return array<int, array<string, mixed>>
     * @throws AiException
     */
    public function prompts(string $name): array
    {
        return $this->fetchList($name, 'prompts/list', 'prompts');
    }

    /**
     * 获取一个提示词，返回原始 result（description 与 messages）。
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     * @throws AiException
     */
    public function getPrompt(string $name, string $prompt, array $arguments = []): array
    {
        // 规范要求 arguments 是对象，参数为空时也不能序列化成数组
        return $this->request($name, 'prompts/get', [
            'name' => $prompt,
            'arguments' => $arguments === [] ? new stdClass() : $arguments,
        ]);
    }

    /**
     * 覆盖项按 key 排序后再签名，避免同一份配置因为键序不同建出两份工具包.
     *
     * @param array<array-key, mixed> $options
     * @return array<array-key, mixed>
     */
    protected function sortKeys(array $options): array
    {
        ksort($options);

        foreach ($options as $key => $value) {
            if (is_array($value)) {
                $options[$key] = $this->sortKeys($value);
            }
        }

        return $options;
    }

    /**
     * 按服务配置与可选的 Agent 级覆盖构建工具包。
     *
     * @param array<string, mixed> $overrides
     * @throws AiException
     */
    protected function buildToolkit(string $name, array $overrides): McpToolkit
    {
        // 只校验配置，不建立连接；连接推迟到首次 tools() 或工具调用
        $this->settings($name);

        $raw = (array) $this->config->get('ai.mcp.servers.' . $name, []);
        $merged = array_replace($raw, $overrides);

        $toolkit = new McpToolkit(
            $name,
            fn (): McpClient => $this->client($name),
            $this->sequencer(),
            isset($merged['prefix']) ? (string) $merged['prefix'] : null,
            isset($merged['guidelines']) ? (string) $merged['guidelines'] : null,
            (float) ($merged['cache_ttl'] ?? $this->getConfig('client.cache_ttl', 60)),
            array_key_exists('required', $merged)
                ? (bool) $merged['required']
                : (bool) $this->getConfig('client.required', true),
            $this->observer(),
        );

        $toolkit->autoApprove(array_key_exists('auto_approve', $merged)
            ? (bool) $merged['auto_approve']
            : (bool) $this->getConfig('client.auto_approve', false));

        if (is_array($merged['only'] ?? null)) {
            $toolkit->only($this->namesOf($merged['only']));
        }

        if (is_array($merged['exclude'] ?? null)) {
            $toolkit->exclude($this->namesOf($merged['exclude']));
        }

        if (is_array($merged['with'] ?? null)) {
            foreach ($merged['with'] as $toolName => $callback) {
                if (is_string($toolName) && is_callable($callback)) {
                    $toolkit->with($toolName, $callback);
                }
            }
        }

        if (is_array($merged['add'] ?? null)) {
            foreach ($merged['add'] as $class) {
                $toolkit->add($this->makeTool($class));
            }
        }

        if (($merged['approval'] ?? false) === true) {
            $toolkit->approveAll();
        } elseif (is_array($merged['approval'] ?? null)) {
            $toolkit->approve($this->namesOf($merged['approval']));
        }

        return $toolkit;
    }

    /**
     * 解析 Agent 侧 mcp 配置，兼容列表与「服务 => 覆盖项」映射两种写法。
     *
     * @return array{0: array<int, string>, 1: array<string, array<string, mixed>>}
     */
    protected function agentMcp(string $agent): array
    {
        $mcp = $this->config->get('ai.agents.' . $agent . '.mcp', []);

        if (! is_array($mcp)) {
            return [[], []];
        }

        if (array_is_list($mcp)) {
            return [$this->namesOf($mcp), []];
        }

        $servers = [];
        $overrides = [];

        foreach ($mcp as $server => $options) {
            if (! is_string($server) || $server === '') {
                continue;
            }

            $servers[] = $server;

            if (is_array($options)) {
                $overrides[$server] = array_intersect_key($options, array_flip(self::AGENT_MCP_OPTIONS));
            }
        }

        return [$servers, $overrides];
    }

    /**
     * @throws AiException
     */
    protected function makeTool(mixed $class): ToolInterface
    {
        if (! is_string($class) || ! class_exists($class)) {
            throw new AiException(sprintf(
                'MCP local tool [%s] is not a valid class name.',
                is_string($class) ? $class : get_debug_type($class)
            ));
        }

        $tool = $this->container->make($class, [], true);

        if (! $tool instanceof ToolInterface) {
            throw new AiException(sprintf(
                'MCP local tool [%s] must implement %s.',
                $class,
                ToolInterface::class
            ));
        }

        return $tool;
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

        // only/exclude/prefix/guidelines/agents/required/cache_ttl/auto_approve/allow_blocking/with/add/approval 属于框架侧装配参数
        $allowBlocking = (bool) ($settings['allow_blocking'] ?? false);

        $localKeys = [
            'only', 'exclude', 'prefix', 'guidelines', 'agents', 'required', 'cache_ttl',
            'auto_approve', 'allow_blocking', 'with', 'add', 'approval',
        ];

        foreach ($localKeys as $key) {
            unset($settings[$key]);
        }

        $transport = $settings['transport'] ?? null;

        if (! $transport instanceof McpTransportInterface && ! isset($settings['command']) && ! isset($settings['url'])) {
            throw new AiException(sprintf(
                'MCP server [%s] needs a "command" for stdio, a "url" for HTTP or a "transport" instance.',
                $name
            ));
        }

        // stdio 的阻塞读会卡住整个事件循环，协程 worker 里默认拒绝，显式 allow_blocking 才放行
        if (isset($settings['command']) && ! $transport instanceof McpTransportInterface && Runtime::isCo() && ! $allowBlocking) {
            throw new AiException(sprintf(
                'MCP server [%s] declares a stdio command inside a coroutine worker; blocking pipe reads '
                . 'would stall the event loop. Use an HTTP MCP server or set allow_blocking=true.',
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
     * MCP 传输不重试：JSON-RPC 的 tools/call 重复执行会产生副作用。
     */
    protected function httpClient(): ?HttpClientInterface
    {
        try {
            return $this->httpClientFactory->make(false);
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

    /**
     * 在同一会话锁内发一次 JSON-RPC 请求，返回 result 部分。
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws AiException
     */
    protected function request(string $name, string $method, array $params = []): array
    {
        try {
            $response = $this->sequencer()->run(
                $name,
                fn (): array => $this->adapter($name)->request($method, $params)
            );
        } catch (AiException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->observer()->server($name, false, $e);

            throw new AiException(
                sprintf('MCP server [%s] %s failed: %s', $name, $method, $e->getMessage()),
                0,
                $e
            );
        }

        $result = $response['result'] ?? null;

        if (! is_array($result)) {
            throw new AiException(sprintf('MCP server [%s] returned a malformed %s response.', $name, $method));
        }

        return $result;
    }

    /**
     * 在同一会话锁内拉取可能分页的列表。
     *
     * @return array<int, array<string, mixed>>
     * @throws AiException
     */
    protected function fetchList(string $name, string $method, string $key): array
    {
        try {
            return $this->sequencer()->run(
                $name,
                fn (): array => $this->adapter($name)->requestList($method, $key)
            );
        } catch (AiException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->observer()->server($name, false, $e);

            throw new AiException(
                sprintf('MCP server [%s] %s failed: %s', $name, $method, $e->getMessage()),
                0,
                $e
            );
        }
    }

    /**
     * 解析并缓存会话；构造函数会握手建连，必须按服务名加锁，避免并发协程各自创建一条会话。
     *
     * @throws AiException
     */
    protected function adapter(string $name): McpClientAdapter
    {
        if (isset($this->clients[$name])) {
            return $this->clients[$name];
        }

        return $this->sequencer()->run('mcp:client:' . $name, function () use ($name): McpClientAdapter {
            if (isset($this->clients[$name])) {
                return $this->clients[$name];
            }

            $settings = $this->settings($name);

            try {
                $client = new McpClientAdapter(
                    $settings,
                    isset($settings['url']) ? $this->httpClient() : null,
                    $this->roots[$name] ?? [],
                    $this->clientRequests[$name] ?? []
                );
            } catch (Throwable $e) {
                $this->observer()->server($name, false, $e);

                throw $e;
            }

            $client->onToolsListChanged(function () use ($name): void {
                $this->observer()->toolsChanged($name);
            });

            $this->observer()->server($name, true);
            $this->registerShutdownCleanup();

            return $this->clients[$name] = $client;
        });
    }

    protected function locker(): ?LockerInterface
    {
        // has() 只覆盖 bindings，实例绑定只出现在 instances，两者任一命中都可用
        if (! $this->container->has(LockerInterface::class) && ! $this->container->exists(LockerInterface::class)) {
            return null;
        }

        try {
            $locker = $this->container->get(LockerInterface::class);

            return $locker instanceof LockerInterface ? $locker : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 进程退出（含 worker stop）时释放会话，避免遗留子进程或连接。
     */
    protected function registerShutdownCleanup(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }

        $this->shutdownRegistered = true;

        register_shutdown_function(function (): void {
            try {
                $this->disconnect();
            } catch (Throwable) {
            }
        });
    }

    protected function observer(): McpObserver
    {
        return $this->observer ??= new McpObserver($this->logger(), $this->dispatcher());
    }

    protected function logger(): ?LoggerInterface
    {
        // has() 只覆盖 bindings，实例绑定只出现在 instances，两者任一命中都可用
        if (! $this->container->has(LoggerInterface::class) && ! $this->container->exists(LoggerInterface::class)) {
            return null;
        }

        try {
            $logger = $this->container->get(LoggerInterface::class);

            return $logger instanceof LoggerInterface ? $logger : null;
        } catch (Throwable) {
            return null;
        }
    }

    protected function dispatcher(): ?EventDispatcherInterface
    {
        // has() 只覆盖 bindings，实例绑定只出现在 instances，两者任一命中都可用
        if (! $this->container->has(EventDispatcherInterface::class) && ! $this->container->exists(EventDispatcherInterface::class)) {
            return null;
        }

        try {
            $dispatcher = $this->container->get(EventDispatcherInterface::class);

            return $dispatcher instanceof EventDispatcherInterface ? $dispatcher : null;
        } catch (Throwable) {
            return null;
        }
    }
}
