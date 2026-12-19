<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Protocol;

use Closure;
use JsonException;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Contracts\ContextualToolHandlerInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpNotificationBroadcasterInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpPromptRegistryInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpResourceRegistryInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpSessionStoreInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpToolRegistryInterface;
use Larmias\Ai\Mcp\Server\Contracts\NotificationSenderInterface;
use Larmias\Ai\Mcp\Server\Message\PromptDefinition;
use Larmias\Ai\Mcp\Server\Message\ResourceDefinition;
use Larmias\Ai\Mcp\Server\Message\ResourceTemplate;
use Larmias\Ai\Mcp\Server\Message\ToolDefinition;
use Larmias\Ai\Mcp\Server\Message\ToolResult;
use Larmias\Ai\Mcp\Server\Session\McpSession;
use NeuronAI\Chat\Messages\ContentBlocks\AudioContent;
use NeuronAI\Chat\Messages\ContentBlocks\ContentBlockInterface;
use NeuronAI\Chat\Messages\ContentBlocks\FileContent;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Tools\ToolOutput;
use stdClass;
use Throwable;

use function array_key_exists;
use function array_map;
use function array_search;
use function array_slice;
use function count;
use function ctype_digit;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_encode;
use function max;
use function microtime;
use function sprintf;
use function stripos;
use function strlen;
use function var_export;

use const JSON_THROW_ON_ERROR;

/**
 * MCP Server 的 JSON-RPC 协议处理，D1 只覆盖 tools 能力。
 */
class McpProtocol
{
    /**
     * RFC 5424 日志级别，logging/setLevel 只接受这些值。
     *
     * @var array<int, string>
     */
    protected const LOG_LEVELS = [
        'debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency',
    ];

    protected McpServerObserver $observer;

    protected SubscriptionRegistry $subscriptions;

    protected ServerRequestRegistry $clientRequests;

    /**
     * 会话 => 日志级别。
     *
     * @var array<string, string>
     */
    protected array $loggingLevels = [];

    /**
     * completion/complete 单次返回的候选上限。
     */
    protected int $completionLimit = 100;

    /**
     * 单条响应允许的最大字节数，0 表示不限制。
     */
    protected int $maxPayloadSize = 0;

    /**
     * @param array<string, mixed> $serverInfo
     * @param array<int, string> $supportedVersions
     */
    public function __construct(
        protected McpToolRegistryInterface $registry,
        protected McpResourceRegistryInterface $resources,
        protected McpPromptRegistryInterface $prompts,
        protected McpSessionStoreInterface $sessions,
        protected bool $sessionEnabled,
        protected array $serverInfo,
        protected array $supportedVersions,
        protected int $pageSize = 50,
        protected ?CancellationRegistry $cancellations = null,
        ?McpServerObserver $observer = null,
        ?SubscriptionRegistry $subscriptions = null,
        protected ?McpNotificationBroadcasterInterface $broadcaster = null,
        ?ServerRequestRegistry $clientRequests = null,
    ) {
        $this->cancellations ??= new CancellationRegistry();
        $this->subscriptions = $subscriptions ?? new SubscriptionRegistry();
        $this->clientRequests = $clientRequests ?? new ServerRequestRegistry();
        $this->observer = $observer ?? new McpServerObserver();

        // page_size 配成 0 或负数会让 nextCursor 停在原地，客户端无限翻页
        $this->pageSize = max(1, $this->pageSize);
    }

    /**
     * @param array<array-key, mixed> $message
     * @return array{payload: null|array<array-key, mixed>, session: null|McpSession}
     */
    public function handle(array $message, ?string $sessionId = null, ?NotificationSenderInterface $sender = null): array
    {
        // JSON-RPC 批量请求：逐条处理，只回有响应的那些
        if (array_is_list($message)) {
            return $this->handleBatch($message, $sessionId, $sender);
        }

        $startedAt = microtime(true);
        $result = $this->dispatch($message, $sessionId, $sender);
        $method = $message['method'] ?? null;

        if (array_key_exists('id', $message) && is_string($method)) {
            $this->observer->request(
                $method,
                $message['id'] ?? null,
                $sessionId,
                microtime(true) - $startedAt,
                ! isset($result['payload']['error'])
            );
        }

        return $result;
    }

    public function endSession(?string $sessionId): void
    {
        // 只结束服务端签发过的会话，避免任何人用别人的标识清空其订阅
        if ($sessionId === null || $this->sessions->get($sessionId) === null) {
            return;
        }

        $this->sessions->delete($sessionId);
        $this->subscriptions->removeSession($sessionId);
        unset($this->loggingLevels[$sessionId]);
        $this->observer->session($sessionId, 'closed');
    }

    /**
     * 向订阅了该 URI 的会话推送 notifications/resources/updated。
     *
     * @return int 实际推送的会话数
     */
    public function notifyResourceUpdated(string $uri): int
    {
        if ($this->broadcaster === null) {
            return 0;
        }

        $subscribers = $this->subscriptions->subscribers($uri);

        foreach ($subscribers as $sessionId) {
            $this->broadcaster->broadcast($sessionId, [
                'jsonrpc' => '2.0',
                'method' => 'notifications/resources/updated',
                'params' => ['uri' => $uri],
            ]);
        }

        return count($subscribers);
    }

    /**
     * 通知客户端工具列表已变更。
     *
     * @param null|string $sessionId 为空表示广播给所有会话
     */
    public function notifyToolsListChanged(?string $sessionId = null): bool
    {
        return $this->broadcast('notifications/tools/list_changed', [], $sessionId);
    }

    /**
     * 通知客户端资源列表已变更。
     */
    public function notifyResourcesListChanged(?string $sessionId = null): bool
    {
        return $this->broadcast('notifications/resources/list_changed', [], $sessionId);
    }

    /**
     * 通知客户端提示词列表已变更。
     */
    public function notifyPromptsListChanged(?string $sessionId = null): bool
    {
        return $this->broadcast('notifications/prompts/list_changed', [], $sessionId);
    }

    /**
     * 按客户端通过 logging/setLevel 设置的级别推送日志。
     *
     * @param array<string, mixed> $data
     */
    public function notifyLogMessage(string $level, array $data, ?string $sessionId = null): bool
    {
        // 指定会话时按其 logging/setLevel 过滤；广播给所有会话时无法逐个过滤
        if ($sessionId !== null && ! $this->levelAllowed($sessionId, $level)) {
            return false;
        }

        return $this->broadcast(
            'notifications/message',
            ['level' => $level, 'data' => $data],
            $sessionId
        );
    }

    /**
     * 某个会话当前的日志级别，未设置时为 null。
     */
    public function loggingLevel(?string $sessionId = null): ?string
    {
        return $this->loggingLevels[$sessionId ?? SubscriptionRegistry::ANONYMOUS] ?? null;
    }

    /**
     * 设置单条响应的字节上限，0 表示不限制。
     */
    public function setMaxPayloadSize(int $bytes): void
    {
        $this->maxPayloadSize = max(0, $bytes);
    }

    public function hasSession(?string $sessionId): bool
    {
        return $sessionId !== null && $this->sessions->get($sessionId) !== null;
    }

    /**
     * 会话设置的级别低于消息级别时丢弃该消息。
     */
    protected function levelAllowed(string $sessionId, string $level): bool
    {
        $configured = $this->loggingLevels[$sessionId] ?? null;

        if ($configured === null) {
            return true;
        }

        $configuredRank = array_search($configured, self::LOG_LEVELS, true);
        $levelRank = array_search($level, self::LOG_LEVELS, true);

        if ($configuredRank === false || $levelRank === false) {
            return true;
        }

        return $levelRank >= $configuredRank;
    }

    /**
     * @param array<int, mixed> $messages
     * @return array{payload: null|array<array-key, mixed>, session: null|McpSession}
     */
    protected function handleBatch(array $messages, ?string $sessionId, ?NotificationSenderInterface $sender): array
    {
        if ($messages === []) {
            return ['payload' => $this->error(null, ErrorCode::INVALID_REQUEST, 'Invalid JSON-RPC request.'), 'session' => null];
        }

        $payloads = [];
        $session = null;

        foreach ($messages as $message) {
            if (! is_array($message) || array_is_list($message)) {
                $payloads[] = $this->error(null, ErrorCode::INVALID_REQUEST, 'Invalid JSON-RPC request.');

                continue;
            }

            $result = $this->handle($message, $sessionId, $sender);

            if ($result['payload'] !== null) {
                $payloads[] = $result['payload'];
            }

            $session ??= $result['session'];
        }

        return ['payload' => $payloads === [] ? null : $payloads, 'session' => $session];
    }

    /**
     * @param array<string, mixed> $message
     * @return array{payload: null|array<string, mixed>, session: null|McpSession}
     */
    protected function dispatch(
        array $message,
        ?string $sessionId = null,
        ?NotificationSenderInterface $sender = null
    ): array {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $hasId = array_key_exists('id', $message);

        // 客户端对服务端反向请求的响应：只有 id 与 result/error，没有 method（result 为 null 也是合法响应）
        if ($method === null && $hasId && (array_key_exists('result', $message) || array_key_exists('error', $message))) {
            $this->clientRequests->resolve($id, $message, $sessionId);

            return ['payload' => null, 'session' => null];
        }

        if (($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($method)) {
            return $this->fail($id, ErrorCode::INVALID_REQUEST, 'Invalid JSON-RPC request.');
        }

        $params = $this->params($message);

        if (! $hasId) {
            $this->notification($method, $params, $sessionId);

            return ['payload' => null, 'session' => null];
        }

        $cancellationKey = ($sessionId ?? '') . ':' . (string) ($id ?? '');
        $context = $method === 'tools/call'
            ? $this->context($params, $sender, $cancellationKey, $sessionId)
            : null;

        try {
            if ($method === 'initialize') {
                return $this->initialize($id, $params);
            }

            $session = null;

            if ($this->sessionEnabled) {
                $session = $sessionId !== null ? $this->sessions->get($sessionId) : null;

                if ($session === null) {
                    return $this->fail($id, ErrorCode::SESSION_NOT_FOUND, 'MCP session not found or expired.');
                }
            }

            $payload = match ($method) {
                'ping' => $this->ok($id, []),
                'tools/list' => $this->ok($id, $this->listTools($params)),
                'tools/call' => $this->ok($id, $this->callTool($params, $context)),
                'resources/list' => $this->ok($id, $this->listResources($params)),
                'resources/templates/list' => $this->ok($id, $this->listResourceTemplates($params)),
                'resources/read' => $this->ok($id, $this->readResource($params)),
                'resources/subscribe' => $this->ok($id, $this->subscribeResource($params, $sessionId)),
                'resources/unsubscribe' => $this->ok($id, $this->unsubscribeResource($params, $sessionId)),
                'prompts/list' => $this->ok($id, $this->listPrompts($params)),
                'prompts/get' => $this->ok($id, $this->getPrompt($params)),
                'completion/complete' => $this->ok($id, $this->complete($params)),
                'logging/setLevel' => $this->ok($id, $this->setLoggingLevel($params, $sessionId)),
                default => $this->error($id, ErrorCode::METHOD_NOT_FOUND, sprintf('Unknown method [%s].', $method)),
            };

            return ['payload' => $payload, 'session' => $session];
        } catch (Throwable $e) {
            $code = $e instanceof AiException
                && in_array($e->getCode(), [
                    ErrorCode::INVALID_REQUEST,
                    ErrorCode::INVALID_PARAMS,
                    ErrorCode::RESOURCE_NOT_FOUND,
                    ErrorCode::RESPONSE_TOO_LARGE,
                    ErrorCode::SESSION_LIMIT,
                ], true)
                ? $e->getCode()
                : ErrorCode::INTERNAL_ERROR;

            // 内部异常原文可能带路径、SQL 与连接串，只写日志，不回给客户端
            if ($code === ErrorCode::INTERNAL_ERROR) {
                $this->observer->failure($method, $e);

                return ['payload' => $this->error($id, $code, 'Internal error.'), 'session' => null];
            }

            return ['payload' => $this->error($id, $code, $e->getMessage()), 'session' => null];
        } finally {
            if ($method === 'tools/call') {
                $this->cancellations?->forget($cancellationKey);
            }
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array{payload: array<string, mixed>, session: null|McpSession}
     */
    protected function initialize(mixed $id, array $params): array
    {
        $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';

        $version = in_array($requested, $this->supportedVersions, true)
            ? $requested
            : (string) ($this->supportedVersions[0] ?? $requested);

        // 会话标识一律由服务端签发：无状态模式也要靠它隔离订阅与 SSE 流，客户端自报的身份不可信
        $session = McpSession::create($version);
        $this->sessions->put($session);
        $this->observer->session($session->id, 'created');

        return [
            'payload' => $this->ok($id, [
                'protocolVersion' => $version,
                'capabilities' => [
                    'tools' => ['listChanged' => true],
                    'resources' => ['listChanged' => true, 'subscribe' => true],
                    'prompts' => ['listChanged' => true],
                    'logging' => new stdClass(),
                ],
                'serverInfo' => $this->serverInfo,
            ]),
            'session' => $session,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    protected function listTools(array $params): array
    {
        $cursor = $params['cursor'] ?? null;
        $offset = is_string($cursor) && ctype_digit($cursor) ? (int) $cursor : 0;
        $all = $this->registry->all();
        $slice = array_slice($all, $offset, $this->pageSize);

        $result = [
            'tools' => array_map(static fn (ToolDefinition $definition): array => $definition->toArray(), $slice),
        ];

        $next = $offset + $this->pageSize;

        if ($next < count($all)) {
            $result['nextCursor'] = (string) $next;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    protected function listResources(array $params): array
    {
        $cursor = $params['cursor'] ?? null;
        $offset = is_string($cursor) && ctype_digit($cursor) ? (int) $cursor : 0;
        $all = $this->resources->all();
        $slice = array_slice($all, $offset, $this->pageSize);

        $result = [
            'resources' => array_map(
                static fn (ResourceDefinition $definition): array => $definition->toArray(),
                $slice
            ),
        ];

        $next = $offset + $this->pageSize;

        if ($next < count($all)) {
            $result['nextCursor'] = (string) $next;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    protected function listResourceTemplates(array $params): array
    {
        $cursor = $params['cursor'] ?? null;
        $offset = is_string($cursor) && ctype_digit($cursor) ? (int) $cursor : 0;
        $all = $this->resources->templates();
        $slice = array_slice($all, $offset, $this->pageSize);

        $result = [
            'resourceTemplates' => array_map(
                static fn (ResourceTemplate $template): array => $template->toArray(),
                $slice
            ),
        ];

        $next = $offset + $this->pageSize;

        if ($next < count($all)) {
            $result['nextCursor'] = (string) $next;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws AiException
     */
    protected function readResource(array $params): array
    {
        $uri = $this->resourceUri($params);

        return $this->limitSize(['contents' => $this->resources->read($uri)->contents]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws AiException
     */
    protected function subscribeResource(array $params, ?string $sessionId): array
    {
        $uri = $this->resourceUri($params);
        $subscriber = $this->subscriberId($sessionId);

        if (! $this->resources->has($uri)) {
            throw new AiException(
                sprintf('MCP resource [%s] is not found.', $uri),
                ErrorCode::RESOURCE_NOT_FOUND
            );
        }

        $this->subscriptions->subscribe($subscriber, $uri);

        return [];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws AiException
     */
    protected function unsubscribeResource(array $params, ?string $sessionId): array
    {
        $this->subscriptions->unsubscribe($this->subscriberId($sessionId), $this->resourceUri($params));

        return [];
    }

    /**
     * 需要会话级状态的请求必须带服务端签发的 Mcp-Session-Id。
     *
     * @throws AiException
     */
    protected function subscriberId(?string $sessionId): string
    {
        if ($sessionId === null || $sessionId === '' || $this->sessions->get($sessionId) === null) {
            throw new AiException(
                'This request needs a session issued by initialize: send the returned Mcp-Session-Id.',
                ErrorCode::INVALID_REQUEST
            );
        }

        return $sessionId;
    }

    /**
     * @param array<string, mixed> $params
     * @throws AiException
     */
    protected function resourceUri(array $params): string
    {
        $uri = $params['uri'] ?? null;

        if (! is_string($uri) || $uri === '') {
            throw new AiException('Resource uri is required.', ErrorCode::INVALID_PARAMS);
        }

        return $uri;
    }

    /**
     * 通过传输层广播一条通知；没有通道时返回 false。
     *
     * @param array<string, mixed> $params
     */
    protected function broadcast(string $method, array $params, ?string $sessionId = null): bool
    {
        if ($this->broadcaster === null) {
            return false;
        }

        $message = ['jsonrpc' => '2.0', 'method' => $method];

        if ($params !== []) {
            $message['params'] = $params;
        }

        $this->broadcaster->broadcast($sessionId, $message);

        return true;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    protected function listPrompts(array $params): array
    {
        $cursor = $params['cursor'] ?? null;
        $offset = is_string($cursor) && ctype_digit($cursor) ? (int) $cursor : 0;
        $all = $this->prompts->all();
        $slice = array_slice($all, $offset, $this->pageSize);

        $result = [
            'prompts' => array_map(
                static fn (PromptDefinition $definition): array => $definition->toArray(),
                $slice
            ),
        ];

        $next = $offset + $this->pageSize;

        if ($next < count($all)) {
            $result['nextCursor'] = (string) $next;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws AiException
     */
    protected function getPrompt(array $params): array
    {
        $name = $params['name'] ?? null;

        if (! is_string($name) || $name === '') {
            throw new AiException('Prompt name is required.', ErrorCode::INVALID_PARAMS);
        }

        $arguments = $params['arguments'] ?? [];

        if (! is_array($arguments)) {
            throw new AiException('Prompt arguments must be an object.', ErrorCode::INVALID_PARAMS);
        }

        return $this->limitSize($this->prompts->get($name, $arguments)->toArray());
    }

    /**
     * 提示词参数与资源模板变量的补全。
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws AiException
     */
    protected function complete(array $params): array
    {
        $ref = $params['ref'] ?? null;
        $argument = $params['argument'] ?? null;

        if (! is_array($ref) || ! is_array($argument)) {
            throw new AiException('Completion needs ref and argument.', ErrorCode::INVALID_PARAMS);
        }

        $name = is_string($argument['name'] ?? null) ? $argument['name'] : '';

        if ($name === '') {
            throw new AiException('Completion argument name is required.', ErrorCode::INVALID_PARAMS);
        }

        $value = is_string($argument['value'] ?? null) ? $argument['value'] : '';
        $callback = $this->completionCallback($ref);

        return ['completion' => $this->completionResult(
            $callback === null ? [] : $callback($name, $value),
            $value
        )];
    }

    /**
     * @param array<string, mixed> $ref
     * @return null|Closure(string, string):array<int, string>
     */
    protected function completionCallback(array $ref): ?Closure
    {
        $type = $ref['type'] ?? null;

        if ($type === 'ref/prompt') {
            $name = is_string($ref['name'] ?? null) ? $ref['name'] : '';

            return $this->prompts->find($name)?->completion;
        }

        if ($type === 'ref/resource') {
            $uri = is_string($ref['uri'] ?? null) ? $ref['uri'] : '';

            return $this->resources->template($uri)?->completion;
        }

        return null;
    }

    /**
     * @param array<int, mixed> $candidates
     * @return array<string, mixed>
     */
    protected function completionResult(array $candidates, string $value): array
    {
        $matched = [];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            // 前缀匹配，忽略大小写；空输入返回全部候选
            if ($value !== '' && stripos($candidate, $value) !== 0) {
                continue;
            }

            $matched[] = $candidate;
        }

        $total = count($matched);
        $values = array_slice($matched, 0, $this->completionLimit);
        $result = ['values' => $values];

        if ($total > count($values)) {
            $result['total'] = $total;
            $result['hasMore'] = true;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws AiException
     */
    protected function setLoggingLevel(array $params, ?string $sessionId): array
    {
        $level = $params['level'] ?? null;

        if (! is_string($level) || ! in_array($level, self::LOG_LEVELS, true)) {
            throw new AiException(
                sprintf('Logging level [%s] is invalid.', is_string($level) ? $level : ''),
                ErrorCode::INVALID_PARAMS
            );
        }

        $this->loggingLevels[$this->subscriberId($sessionId)] = $level;

        return [];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws AiException
     */
    protected function callTool(array $params, ?RequestContext $context = null): array
    {
        $name = $params['name'] ?? null;

        if (! is_string($name) || $name === '') {
            throw new AiException('Tool name is required.', ErrorCode::INVALID_PARAMS);
        }

        $arguments = $params['arguments'] ?? [];

        if (! is_array($arguments)) {
            throw new AiException('Tool arguments must be an object.', ErrorCode::INVALID_PARAMS);
        }

        $definition = $this->registry->find($name);

        if ($definition === null) {
            throw new AiException(sprintf('Tool [%s] is not registered.', $name), ErrorCode::INVALID_PARAMS);
        }

        foreach ((array) ($definition->schema['required'] ?? []) as $key) {
            if (is_string($key) && ! array_key_exists($key, $arguments)) {
                throw new AiException(
                    sprintf('Missing required tool argument [%s].', $key),
                    ErrorCode::INVALID_PARAMS
                );
            }
        }

        $startedAt = microtime(true);

        try {
            $result = $definition->source instanceof ContextualToolHandlerInterface && $context !== null
                ? $definition->source->handleWithContext($arguments, $context)
                : ($definition->handler)($arguments);

            $payload = $this->limitSize($this->normalize($result));
            $this->observer->tool($name, microtime(true) - $startedAt, (bool) ($payload['isError'] ?? false));

            return $payload;
        } catch (Throwable $e) {
            $this->observer->tool($name, microtime(true) - $startedAt, true);
            // 异常原文可能带 SQL、路径等信息，只进日志
            $this->observer->failure('tools/call ' . $name, $e);

            // 工具执行失败交给模型恢复，不升级成协议错误
            return $this->normalize(ToolResult::error($e->getMessage()));
        }
    }

    /**
     * 限制单条响应的大小，避免超大结果打满连接。
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws AiException
     */
    protected function limitSize(array $payload): array
    {
        if ($this->maxPayloadSize <= 0) {
            return $payload;
        }

        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

        if (strlen($encoded) > $this->maxPayloadSize) {
            throw new AiException(
                sprintf('Response exceeds the configured limit of %d bytes.', $this->maxPayloadSize),
                ErrorCode::RESPONSE_TOO_LARGE
            );
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     * @throws JsonException
     */
    protected function normalize(mixed $result): array
    {
        if ($result instanceof ToolResult) {
            $payload = ['content' => $result->content];

            if ($result->structuredContent !== null) {
                $payload['structuredContent'] = $result->structuredContent;
            }

            if ($result->isError) {
                $payload['isError'] = true;
            }

            return $payload;
        }

        if ($result instanceof ToolOutput) {
            $payload = ['content' => array_map($this->content(...), $result->getBlocks())];

            if ($result->isError()) {
                $payload['isError'] = true;
            }

            return $payload;
        }

        if (is_string($result)) {
            return ['content' => [['type' => 'text', 'text' => $result]]];
        }

        if (is_int($result) || is_float($result) || is_bool($result) || $result === null) {
            return ['content' => [[
                'type' => 'text',
                'text' => $result === null ? '' : var_export($result, true),
            ]]];
        }

        $json = json_encode($result, JSON_THROW_ON_ERROR);
        $payload = ['content' => [['type' => 'text', 'text' => $json]]];

        if (is_array($result)) {
            $payload['structuredContent'] = $result;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     * @throws JsonException
     */
    protected function content(ContentBlockInterface $block): array
    {
        return match (true) {
            $block instanceof TextContent => [
                'type' => 'text',
                'text' => $block->getContent(),
            ],
            $block instanceof ImageContent => [
                'type' => 'image',
                'data' => $block->getContent(),
                'mimeType' => $block->mediaType,
            ],
            $block instanceof AudioContent => [
                'type' => 'audio',
                'data' => $block->getContent(),
                'mimeType' => $block->mediaType,
            ],
            $block instanceof FileContent => [
                'type' => 'resource',
                'resource' => [
                    'uri' => $block->filename ?? '',
                    'mimeType' => $block->mediaType,
                    'blob' => $block->getContent(),
                ],
            ],
            default => [
                'type' => 'text',
                'text' => json_encode($block->toArray(), JSON_THROW_ON_ERROR),
            ],
        };
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function notification(string $method, array $params, ?string $sessionId): void
    {
        if ($method === 'notifications/cancelled') {
            $requestId = $params['requestId'] ?? null;

            // 非法的 requestId 不进入取消表：键会被原样保存，长度必须有上限
            if (is_int($requestId) || (is_string($requestId) && $requestId !== '' && strlen($requestId) <= 128)) {
                $this->cancellations?->cancel(($sessionId ?? '') . ':' . (string) $requestId);
            }

            return;
        }

        if ($method !== 'notifications/initialized' || ! $this->sessionEnabled || $sessionId === null) {
            return;
        }

        $session = $this->sessions->get($sessionId);

        if ($session !== null) {
            $session->initialized = true;
            $this->sessions->put($session);
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function context(
        array $params,
        ?NotificationSenderInterface $sender,
        string $key,
        ?string $sessionId = null
    ): RequestContext {
        $meta = $params['_meta'] ?? null;
        $token = is_array($meta) ? ($meta['progressToken'] ?? null) : null;

        $progress = $sender !== null && (is_int($token) || is_string($token))
            ? new ProgressReporter($sender, $token)
            : null;

        return new RequestContext($progress, $this->cancellations?->token($key), $sessionId);
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    protected function params(array $message): array
    {
        $params = $message['params'] ?? [];

        return is_array($params) ? $params : [];
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    protected function ok(mixed $id, array $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    protected function error(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }

    /**
     * @return array{payload: array<string, mixed>, session: null}
     */
    protected function fail(mixed $id, int $code, string $message): array
    {
        return ['payload' => $this->error($id, $code, $message), 'session' => null];
    }
}
