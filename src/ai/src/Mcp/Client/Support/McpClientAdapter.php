<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Client\Support;

use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\MCP\McpClient;
use NeuronAI\MCP\McpException;
use NeuronAI\MCP\StreamableHttpTransport;
use stdClass;
use Throwable;

use function array_filter;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function sprintf;

/**
 * 在 neuron 的 McpClient 之上开放通用 JSON-RPC 请求、进度通知与取消。
 *
 * neuron 只实现了 tools/list 与 tools/call，request() 是 protected，且 exchange() 会把所有
 * 通知直接丢弃。这里放宽可见性、补上游标分页，并在等待响应时把 notifications/progress
 * 交给调用方；会话建立、协议协商、断线重建与传输实现仍然复用父类。
 */
class McpClientAdapter extends McpClient
{
    protected const METHOD_NOT_FOUND = -32601;

    protected const INTERNAL_ERROR = -32603;

    /**
     * 当前在途请求的 JSON-RPC id，取消时使用。
     */
    protected ?int $activeRequestId = null;

    /**
     * progressToken => 进度回调。
     *
     * @var array<string, callable(array<string, mixed>): void>
     */
    protected array $progressHandlers = [];

    protected int $progressTokenSeq = 0;

    /**
     * 服务端 initialize 下发的用法说明。
     */
    protected ?string $instructions = null;

    /**
     * 工具列表版本：每次收到 notifications/tools/list_changed 递增。
     */
    protected int $toolsVersion = 0;

    /**
     * @var array<int, callable(): void>
     */
    protected array $toolsChangedHandlers = [];

    /**
     * 暴露给服务端的 roots/list。
     *
     * @var array<int, array<string, mixed>>
     */
    protected array $roots = [];

    /**
     * 服务端反向请求处理器。
     *
     * @var array<string, callable(array<string, mixed>): array<string, mixed>>
     */
    protected array $serverRequestHandlers = [];

    /**
     * @param array<string, mixed> $config
     * @param array<int, array<string, mixed>> $roots
     * @param array<string, callable(array<string, mixed>): array<string, mixed>> $serverRequestHandlers
     * @throws McpException
     */
    public function __construct(
        array $config,
        ?HttpClientInterface $httpClient = null,
        array $roots = [],
        array $serverRequestHandlers = [],
    ) {
        $this->serverRequestHandlers = $serverRequestHandlers;

        if ($roots !== []) {
            $this->roots = $roots;
            $this->serverRequestHandlers['roots/list'] = $this->rootsHandler();
        }

        // 父类构造函数会立刻握手，能力声明必须在之前准备好
        parent::__construct($config, $httpClient);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws McpException
     */
    public function request(string $method, array $params = []): array
    {
        return parent::request($method, $params);
    }

    /**
     * 按 nextCursor 连续翻页，把每页的 $key 列表拼成一个数组。
     *
     * @param array<string, mixed> $params
     * @return array<int, array<string, mixed>>
     * @throws McpException
     */
    public function requestList(string $method, string $key, array $params = []): array
    {
        $items = [];
        $cursor = null;
        $followed = [];

        do {
            $response = $this->request(
                $method,
                $cursor === null ? $params : [...$params, 'cursor' => $cursor]
            );
            $page = $response['result'][$key] ?? null;

            if (is_array($page)) {
                foreach ($page as $item) {
                    if (is_array($item)) {
                        $items[] = $item;
                    }
                }
            }

            $next = $response['result']['nextCursor'] ?? null;
            $cursor = is_string($next) && $next !== '' ? $next : null;

            // 同一个游标被返回两次说明服务端分页无法收敛，继续翻页会永远停不下来
            if ($cursor !== null && in_array($cursor, $followed, true)) {
                throw new McpException(
                    'The MCP server sent the same ' . $method . ' cursor twice, so its pagination never ends'
                );
            }

            if ($cursor !== null) {
                $followed[] = $cursor;
            }
        } while ($cursor !== null);

        return $items;
    }

    /**
     * 带进度的 tools/call：注册 progressToken，等待响应期间把 notifications/progress 交给回调。
     *
     * @param array<string, mixed> $arguments
     * @param null|callable(array<string, mixed>): void $onProgress
     * @return array<string, mixed>
     * @throws McpException
     */
    public function callToolWithProgress(string $toolName, array $arguments = [], ?callable $onProgress = null): array
    {
        $arguments = array_filter($arguments, static fn (mixed $value): bool => $value !== null);

        $params = [
            'name' => $toolName,
            'arguments' => $arguments === [] ? new stdClass() : $arguments,
        ];
        $token = null;

        if ($onProgress !== null) {
            $token = 'larmias-' . ++$this->progressTokenSeq;
            $this->progressHandlers[$token] = $onProgress;
            $params['_meta'] = ['progressToken' => $token];
        }

        try {
            return $this->request('tools/call', $params);
        } finally {
            if (is_string($token)) {
                unset($this->progressHandlers[$token]);
            }
        }
    }

    /**
     * 取消当前或指定的在途请求。
     *
     * 取消是"通知 + 继续等待响应"：服务端收到后会尽快结束该请求。传输无法并发写时返回 false。
     */
    public function cancel(?int $requestId = null, string $reason = 'Cancelled by client'): bool
    {
        $id = $requestId ?? $this->activeRequestId;

        if ($id === null || ! $this->canNotifyWhileWaiting()) {
            return false;
        }

        try {
            $this->transport->send([
                'jsonrpc' => '2.0',
                'method' => 'notifications/cancelled',
                'params' => ['requestId' => $id, 'reason' => $reason],
            ]);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    public function activeRequestId(): ?int
    {
        return $this->activeRequestId;
    }

    /**
     * 服务端 initialize 时下发的用法说明，未提供时为 null。
     */
    public function instructions(): ?string
    {
        return $this->instructions;
    }

    /**
     * 工具列表版本，收到 notifications/tools/list_changed 后递增。
     */
    public function toolsVersion(): int
    {
        return $this->toolsVersion;
    }

    /**
     * 注册工具列表变更回调。
     *
     * @param callable(): void $handler
     */
    public function onToolsListChanged(callable $handler): void
    {
        $this->toolsChangedHandlers[] = $handler;
    }

    /**
     * 注册服务端反向请求的处理器，例如 sampling/createMessage、elicitation/create。
     *
     * 必须在会话建立前注册，capabilities 才会声明对应能力。
     *
     * @param callable(array<string, mixed>): array<string, mixed> $handler
     */
    public function onServerRequest(string $method, callable $handler): void
    {
        $this->serverRequestHandlers[$method] = $handler;
    }

    /**
     * 设置 roots/list 的返回内容。
     *
     * @param array<int, array<string, mixed>> $roots
     */
    public function setRoots(array $roots): void
    {
        $this->roots = $roots;
        $this->serverRequestHandlers['roots/list'] = $this->rootsHandler();
    }

    /**
     * 当前会向服务端声明的客户端能力。
     *
     * @return array<string, mixed>|stdClass
     */
    public function clientCapabilities(): array|stdClass
    {
        // Streamable HTTP 无法在等待响应期间回包，声明了能力也接不住，直接不声明
        if (! $this->canNotifyWhileWaiting()) {
            return new stdClass();
        }

        $capabilities = [];

        if (isset($this->serverRequestHandlers['roots/list'])) {
            $capabilities['roots'] = ['listChanged' => false];
        }

        if (isset($this->serverRequestHandlers['sampling/createMessage'])) {
            $capabilities['sampling'] = new stdClass();
        }

        if (isset($this->serverRequestHandlers['elicitation/create'])) {
            $capabilities['elicitation'] = new stdClass();
        }

        return $capabilities === [] ? new stdClass() : $capabilities;
    }

    /**
     * 与父类一致地发一次请求，区别是等待响应期间会分发通知而不是直接丢弃。
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws McpException
     */
    protected function exchange(string $method, array $params): array
    {
        if ($method === 'initialize') {
            // 父类把 capabilities 固定成空对象，这里替换成实际注册的反向能力
            $params['capabilities'] = $this->clientCapabilities();
        }

        $request = ['jsonrpc' => '2.0', 'id' => ++$this->requestId, 'method' => $method];

        if ($params !== []) {
            $request['params'] = $params;
        }

        $this->activeRequestId = $request['id'];

        try {
            // send() 抛异常时也必须复位，否则 cancel() 会把残留的 id 当成在途请求
            $this->transport->send($request);

            do {
                $message = $this->transport->receive();

                if (isset($message['method'])) {
                    if (isset($message['id'])) {
                        // 服务端反向请求（sampling / roots / elicitation），立即回包后继续等待
                        $this->answerServerRequest($message);
                    } else {
                        $this->dispatchNotification($message);
                    }
                }
            } while (isset($message['method']) || ($message['id'] ?? null) !== $request['id']);
        } finally {
            $this->activeRequestId = null;
        }

        if (isset($message['error'])) {
            throw new McpException(
                (string) ($message['error']['message'] ?? "The MCP server refused {$method}"),
                (int) ($message['error']['code'] ?? 0),
            );
        }

        if ($method === 'initialize') {
            $instructions = $message['result']['instructions'] ?? null;
            $this->instructions = is_string($instructions) && $instructions !== '' ? $instructions : null;
        }

        return $message;
    }

    /**
     * @return callable(array<string, mixed>): array<string, mixed>
     */
    protected function rootsHandler(): callable
    {
        return fn (array $params): array => ['roots' => $this->roots];
    }

    /**
     * 处理服务端发起的请求并回包。
     *
     * @param array<string, mixed> $message
     */
    protected function answerServerRequest(array $message): void
    {
        // Streamable HTTP 的 send() 会覆盖在途响应，只能在支持并发写的传输上回包
        if (! $this->canNotifyWhileWaiting()) {
            return;
        }

        $method = (string) ($message['method'] ?? '');
        $params = $message['params'] ?? null;
        $handler = $this->serverRequestHandlers[$method] ?? null;

        try {
            if ($handler === null) {
                throw new McpException(
                    sprintf('Unsupported MCP client request [%s].', $method),
                    self::METHOD_NOT_FOUND
                );
            }

            $result = $handler(is_array($params) ? $params : []);

            $response = [
                'jsonrpc' => '2.0',
                'id' => $message['id'] ?? null,
                'result' => $result,
            ];
        } catch (Throwable $e) {
            $response = [
                'jsonrpc' => '2.0',
                'id' => $message['id'] ?? null,
                'error' => [
                    'code' => $e instanceof McpException ? (int) $e->getCode() : self::INTERNAL_ERROR,
                    'message' => $e->getMessage(),
                ],
            ];
        }

        try {
            $this->transport->send($response);
        } catch (Throwable) {
            // 回包失败只能让服务端按超时处理，不能影响当前请求
        }
    }

    /**
     * @param array<string, mixed> $message
     */
    protected function dispatchNotification(array $message): void
    {
        $method = $message['method'] ?? null;

        if ($method === 'notifications/tools/list_changed') {
            ++$this->toolsVersion;

            foreach ($this->toolsChangedHandlers as $handler) {
                try {
                    $handler();
                } catch (Throwable) {
                    // 变更回调只是旁路观测，不能影响请求本身
                }
            }

            return;
        }

        if ($method !== 'notifications/progress') {
            return;
        }

        $params = $message['params'] ?? null;

        if (! is_array($params)) {
            return;
        }

        $token = $params['progressToken'] ?? null;
        $handler = is_int($token) || is_string($token) ? ($this->progressHandlers[$token] ?? null) : null;

        if ($handler === null) {
            return;
        }

        try {
            $handler($params);
        } catch (Throwable) {
            // 进度回调只是旁路观测，不能影响请求本身
        }
    }

    /**
     * Streamable HTTP 的 send() 用实例状态保存响应，等待期间再发通知会覆盖在途请求的响应。
     */
    protected function canNotifyWhileWaiting(): bool
    {
        return ! $this->transport instanceof StreamableHttpTransport;
    }
}
