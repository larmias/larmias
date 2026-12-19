# MCP

MCP（Model Context Protocol）客户端用于把外部 MCP 服务暴露的工具挂到 Agent 上，并提供 resources、prompts 的读取接口。实现位于 `Larmias\Ai\Mcp`，配置位于 `ai.mcp`，底层复用 neuron 的 MCP 客户端。

## 配置

```php
return [
    'mcp' => [
        'client' => [
            // 单次请求超时，秒；服务配置里的 timeout 优先
            'timeout' => (float) env('AI_MCP_TIMEOUT', '30'),
            // tools/list 缓存秒数，0 表示每次都拉取；服务配置里的 cache_ttl 优先
            'cache_ttl' => (float) env('AI_MCP_CACHE_TTL', '60'),
            // 服务不可用时是否中断对话；服务配置里的 required 优先（只影响 tools/list 阶段）
            'required' => (bool) env('AI_MCP_REQUIRED', 'true'),
            // 未声明注解的远端工具是否默认自动批准；默认 false 保持需要审批
            'auto_approve' => (bool) env('AI_MCP_AUTO_APPROVE', 'false'),
        ],
        'servers' => [
            'remote' => [
                'url' => env('AI_MCP_REMOTE_URL', 'https://example.com/mcp'),
                'token' => env('AI_MCP_REMOTE_TOKEN', ''),
                'headers' => [],
                'prefix' => 'remote_',
                'only' => [],
                'exclude' => [],
                'guidelines' => '',
                'required' => true,
                'cache_ttl' => 60,
                'auto_approve' => false,
                'agents' => ['*'],
            ],
        ],
    ],
];
```

### 服务配置

| 键 | 说明 |
| --- | --- |
| `url` | HTTP MCP 地址，走框架协程 HTTP 客户端 |
| `command` / `args` / `env` | stdio 服务启动命令 |
| `transport` | 自定义 `McpTransportInterface` 实例，优先于 `url` / `command` |
| `token` / `headers` | 静态鉴权，`token` 会拼成 `Authorization: Bearer` |
| `timeout` | 单次请求超时，默认取 `ai.mcp.client.timeout` |
| `prefix` | 工具名前缀，非法字符会归一化为 `_` |
| `only` / `exclude` | 按远端工具名过滤 |
| `guidelines` | 追加到系统提示词的用法说明 |
| `required` | `false` 时 `tools/list` 失败只跳过该服务工具，不中断对话；单次工具调用失败始终转成工具错误交给模型 |
| `cache_ttl` | `tools/list` 缓存秒数，`0` 表示不缓存 |
| `auto_approve` | `true` 时未声明协议注解的远端工具默认不要求审批；默认 `false` 保持需要审批，显式 `destructiveHint` 仍会要求审批 |
| `allow_blocking` | 协程 worker 中允许 stdio 阻塞，默认 `false` |
| `agents` | 服务侧声明挂到哪些 Agent，`*` 表示全部 |
| `with` | `远端工具名 => 回调`，可就地修改工具或返回替代实例 |
| `add` | 本地工具类名列表，会解析并追加到该服务工具包 |
| `approval` | `true` 表示全部远端工具需审批；数组表示指定远端工具名需审批 |

> stdio 的进程管道是阻塞读，只适合 CLI 或独立进程。在协程 worker 中默认拒绝配置 `command`，确认会阻塞事件循环时才设置 `allow_blocking => true`。

## 挂到 Agent

服务侧可以用 `agents` 声明，Agent 侧也可以用 `mcp` 显式选择。支持列表写法：

```php
'ai' => [
    'agents' => [
        'support' => [
            'class' => App\Ai\SupportAgent::class,
            'mcp' => ['remote', 'fs'],
        ],
    ],
],
```

也支持映射写法，对单个服务做 Agent 级覆盖：

```php
'ai' => [
    'agents' => [
        'support' => [
            'class' => App\Ai\SupportAgent::class,
            'mcp' => [
                'remote' => [
                    'only' => ['search'],
                    'prefix' => 'support_',
                    'guidelines' => '只允许检索，不要写入。',
                    'required' => false,
                    'cache_ttl' => 0,
                    'auto_approve' => true,
                ],
            ],
        ],
    ],
],
```

Agent 级可覆盖的键只有 `only`、`exclude`、`prefix`、`guidelines`、`required`、`cache_ttl`、`auto_approve`；连接参数仍由服务配置决定。

## 使用

```php
use Larmias\Ai\Facade\Ai;

$agent = Ai::agent(App\Ai\SupportAgent::class);
```

`Ai::agent()` 同时接受别名和类名。传入类名时会按 `ai.agents.*.class` 反查别名，因此 `mcp`、`skills` 等配置仍然生效。

需要直接操作 MCP 客户端时使用 `Mcp` Facade：

```php
use Larmias\Ai\Facade\Mcp;

Mcp::names('support');        // 该 Agent 挂载的服务名
Mcp::toolkits('support');     // 已装配的工具包
Mcp::healthCheck();           // 主动请求 tools/list，返回 [服务 => bool]
Mcp::disconnect('remote');    // 关闭会话，下次访问重新建连
Mcp::refresh();               // 丢弃会话与工具列表缓存
```

### 资源与提示词

除了工具，客户端也可以直接读取远端服务的 resources 与 prompts，五个方法都按服务名调用，并复用同一会话与串行锁：

```php
use Larmias\Ai\Facade\Mcp;

// 资源列表与模板列表，自动跟随 nextCursor 翻页
$resources = Mcp::resources('remote');          // array<int, array<string, mixed>>
$templates = Mcp::resourceTemplates('remote');  // array<int, array<string, mixed>>

// 读取资源内容，返回 contents 列表
$contents = Mcp::readResource('remote', 'file:///readme.md');

// 提示词列表与获取
$prompts = Mcp::prompts('remote');
$prompt = Mcp::getPrompt('remote', 'greet', ['name' => 'larmias']);
```

返回值是协议原始结构，不做二次映射：

| 方法 | 对应协议 | 返回值 |
| --- | --- | --- |
| `resources()` | `resources/list` | `resources` 数组，已合并所有分页 |
| `resourceTemplates()` | `resources/templates/list` | `resourceTemplates` 数组 |
| `readResource()` | `resources/read` | `contents` 数组，元素含 `uri`、`mimeType`、`text` 或 `blob` |
| `prompts()` | `prompts/list` | `prompts` 数组 |
| `getPrompt()` | `prompts/get` | 原始 `result`，含 `description` 与 `messages` |

- 这些方法每次都会真实请求服务端，不走 `cache_ttl` 缓存（资源内容与提示词可能随时变化）
- `getPrompt()` 的 `arguments` 为空时按协议要求序列化成对象 `{}`，不是数组 `[]`
- 服务端返回 JSON-RPC error 或传输失败统一抛 `AiException`，消息里带服务名与方法名
- 分页游标重复返回时直接抛 `AiException`，避免死循环

### 进度与取消

工具调用会自动带上 `_meta.progressToken`，等待响应期间收到的 `notifications/progress` 会写 `debug` 日志并派发 `McpToolProgressEvent`（字段：`server`、`tool`、`progress`、`total`、`message`）。

需要自己接管进度时，直接用管理器返回的适配器客户端（`McpClientAdapter` 是 `McpClient` 的子类）：

```php
use Larmias\Ai\Facade\Mcp;

$client = Mcp::client('remote');

$response = $client->callToolWithProgress('long_task', ['id' => 1], function (array $params): void {
    // $params: progressToken、progress、total、message
});
```

取消在途请求：

```php
Mcp::cancel('remote');   // 取消该服务当前在途请求
```

- 取消会发送 `notifications/cancelled`，但**不会中断本地等待**：调用方仍需等原请求返回（通常是错误或提前结束的结果）
- 服务未建连、没有在途请求、或传输不支持并发写时返回 `false`
- Streamable HTTP 传输暂不支持：它的 `send()` 用实例状态保存响应，等待期间再发通知会覆盖在途响应
- HTTP 传输使用非流式请求：进度通知在工具调用结束后才一次性分发，需要实时进度请使用 stdio 或 SSE 传输
- 进度回调是旁路观测：回调内部抛异常会被吞掉，不影响工具调用本身

### 反向请求（roots / sampling）

服务端也可以向客户端发起请求。注册处理器后，客户端会在 `initialize` 时声明对应能力：

```php
use Larmias\Ai\Facade\Mcp;

// 告诉服务端可以访问哪些工作区
Mcp::setRoots('remote', [
    ['uri' => 'file:///workspace/project', 'name' => 'project'],
]);

// 服务端请求采样时用本地模型代跑
Mcp::onClientRequest('remote', 'sampling/createMessage', function (array $params): array {
    return [
        'role' => 'assistant',
        'content' => ['type' => 'text', 'text' => '...'],
        'model' => 'deepseek-chat',
    ];
});

// 服务端请求用户输入
Mcp::onClientRequest('remote', 'elicitation/create', fn (array $params): array => [
    'action' => 'accept',
    'content' => ['name' => 'Ada'],
]);
```

- 必须在首次建连前注册：能力声明只在 `initialize` 时发出，建连后注册只影响后续请求处理
- `setRoots()` 声明 `roots`，`sampling/createMessage` 声明 `sampling`，`elicitation/create` 声明 `elicitation`
- 未注册的服务端请求回 `-32601`，处理器抛异常回 `-32603` 与异常信息
- Streamable HTTP 传输下不声明任何反向能力（等待响应期间无法回包），stdio 与 SSE 传输可用

### 服务端说明与工具变更

服务端在 `initialize` 时下发的 `instructions` 会被保存：

```php
Mcp::instructions('remote');   // 读取服务端用法说明，会确保会话已建立
```

工具包会把这份说明并入 `guidelines()`：配置的 `guidelines` 在前，服务端 `instructions` 在后，一起进入系统提示词。读取时只使用**已解析**的客户端，不会为了拿说明而额外建连。

服务端推送 `notifications/tools/list_changed` 时：

- 本地 `tools/list` 缓存（`cache_ttl`）立即失效，下一次取工具会重新拉取
- 写 `debug` 日志并派发 `McpToolsListChangedEvent`（字段：`server`）

> 客户端是同步一问一答模型，通知只在等待某个响应时才会被读取，因此工具变更最快在"下一次请求"时生效。

## 运行机制

- 同一服务的 `tools/list`、`tools/call`、`resources/*`、`prompts/*` 会经协程锁串行化，避免请求帧与响应帧交错。
- 客户端在首次拉取工具或调用工具时才建连，装配 Agent 本身不会连接。
- `tools/list` 结果按 `cache_ttl` 缓存，但每次解析仍会新建远端工具实例；收到 `tools/list_changed` 后缓存立即失效。
- 连接、断开、失败、工具调用、工具进度与工具列表变更会写日志并派发 `McpServerEvent`、`McpToolCallEvent`、`McpToolProgressEvent`、`McpToolsListChangedEvent`（需要对应组件）。
- 进程退出时自动释放会话，避免遗留 stdio 子进程或连接。

> 协程 worker 中需要框架的协程锁（`Larmias\Contracts\Sync\LockerInterface`）。缺失时 MCP 调用会直接抛 `AiException`，不会静默并发执行。

## 注意事项

- 工具名会归一化为模型接口允许的字符集，超过 64 字节会截断并追加摘要。
- 多服务工具重名时，建议给每个服务配置不同的 `prefix`。
- 工具调用失败（请求错误、传输异常或内容解析失败）都会转成工具错误交给模型恢复；`required` 只影响 `tools/list` 阶段服务不可用时是否中断对话。
- `approval` 配置显式强制审批时优先级最高；`auto_approve` 只控制未声明注解工具的默认审批行为。

## 作为 MCP Server

D1 版本支持 HTTP + tools，把 Larmias 的工具通过 MCP 协议暴露给外部客户端。

### 配置

```php
'ai' => [
    'mcp' => [
        'server' => [
            'server' => 'http',
            'path' => '/mcp',
            'middleware' => [],
            'scan' => [],
            'page_size' => 50,
            'max_body_size' => 1048576,
            'max_response_size' => 4194304, // 单条响应上限，0 表示不限制
            'auth' => [
                'mode' => 'token',           // none|token|signature
                'token' => env('MCP_TOKEN', ''),
                'header' => 'Authorization',
                'signature_secret' => env('MCP_SIGNATURE_SECRET', ''),
                'signature_window' => 300,
                'signature_header' => 'X-MCP-Signature',
                'timestamp_header' => 'X-MCP-Timestamp',
                'nonce_header' => 'X-MCP-Nonce',
            ],
            'rate_limit' => [
                'enabled' => false,
                'max' => 120,
                'window' => 60,
                'store' => null,
                'prefix' => 'mcp:rate:',
                'trusted_proxies' => [],                  // 可信代理 IP 或 CIDR
                'client_ip_header' => 'X-Forwarded-For',  // 可信代理下用于取客户端 IP 的头
            ],
            'origin' => ['allow' => []],
            'session' => [
                'driver' => 'none', // none|memory|cache
                'store' => null,
                'prefix' => 'mcp:session:',
                'ttl' => 1800,
                'max' => 10000,     // memory 驱动单进程会话数上限
            ],
            'stdio' => ['max_line_length' => 1048576],
            'sse' => [
                'enabled' => true,
                'keep_alive' => 15,
                'max_stream_seconds' => 300,
                'max_streams' => 1000,            // 单 worker 的 SSE 流总数上限
                'max_streams_per_session' => 4,   // 单个会话的 SSE 流上限
            ],
            'protocol' => ['versions' => ['2025-06-18', '2025-03-26', '2024-11-05']],
            'server_info' => ['name' => 'larmias', 'version' => ''],
            'tools' => [App\Mcp\Tools\OrderQueryTool::class],
            'ai_tools' => [App\Ai\Tools\FetchUrlTool::class],
            'resources' => [App\Mcp\Resources\ReadmeResource::class],
            'prompts' => [App\Mcp\Prompts\GreetPrompt::class],
        ],
    ],
],
```

### 注册工具

实现 `Larmias\Ai\Mcp\Server\Contracts\McpToolHandlerInterface`：

```php
class OrderQueryTool implements McpToolHandlerInterface
{
    public function name(): string { return 'order_query'; }
    public function description(): string { return '查询订单状态'; }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['order_id' => ['type' => 'string']],
            'required' => ['order_id'],
        ];
    }

    public function handle(array $arguments): mixed
    {
        return ['status' => 'paid'];
    }
}
```

也可以直接继承 `Larmias\Ai\Agent\Tools\Tool` 并加入 `ai_tools`，框架会自动把工具属性转成 JSON Schema：

```php
class FetchUrlTool extends \Larmias\Ai\Agent\Tools\Tool
{
    protected string $name = 'fetch_url';
    protected ?string $description = '抓取网页内容';

    public function __invoke(string $url): string
    {
        return file_get_contents($url);
    }
}
```

工具参数按 AI Tool 的常规方式用 `properties()` 声明，框架会转成 MCP 的 `inputSchema`。

或者用注解标记，交给扫描器注册：

```php
#[McpTool(name: 'fetch_url', description: '抓取网页内容')]
class FetchUrlTool extends \Larmias\Ai\Agent\Tools\Tool
{
}
```

`#[McpTool]` 的 `name` / `description` 会覆盖工具自身的定义；类需要实现 `McpToolHandlerInterface` 或继承 AI `Tool`。

### 注册资源与提示

资源类实现 `McpResourceHandlerInterface`：

```php
class ReadmeResource implements McpResourceHandlerInterface
{
    public function resources(): array
    {
        return [new ResourceDefinition('file:///readme', 'README', 'Project readme.', 'text/plain')];
    }

    public function templates(): array
    {
        return [new ResourceTemplate('file:///logs/{name}', 'Logs')];
    }

    public function read(string $uri): ResourceResult
    {
        return ResourceResult::text($uri, file_get_contents('/data/readme.md'), 'text/markdown');
    }
}
```

`resources/read` 的匹配顺序：

1. 先按 URI 精确匹配 `resources()` 返回的静态资源
2. 未命中时，按注册顺序尝试 `templates()` 返回的模板，命中就交给同一个 handler 的 `read()`
3. 两者都不命中才返回 `-32002`

模板匹配由注册表完成，handler 不需要自己解析 URI 模板：

- `{var}` 匹配单段（不含 `/`），`{+var}` 可以跨路径段
- 字面部分按正则转义，`file:///a.b/{id}` 不会匹配 `file:///axb/1`
- `{?var}`、`{&var}`、`{/var}` 等 RFC 6570 操作符不支持，这类模板只用于展示、不参与读取
- 同一 `uriTemplate` 只能注册一次

提示词类实现 `McpPromptHandlerInterface`：

```php
class GreetPrompt implements McpPromptHandlerInterface
{
    public function prompts(): array
    {
        return [new PromptDefinition(
            'greet',
            'Greet a person.',
            [['name' => 'name', 'description' => 'Person name', 'required' => true]],
            fn (array $arguments): PromptResult => PromptResult::user('Hello ' . $arguments['name'])
        )];
    }

    public function get(string $name, array $arguments): PromptResult
    {
        return PromptResult::user('Hello ' . $arguments['name']);
    }
}
```

也可以用 `#[McpResource]`、`#[McpPrompt]` 注解标记类，交给扫描器注册。

### 端点与协议

| 方法 | 行为 |
| --- | --- |
| `POST /mcp` | 处理 JSON-RPC 请求；`Accept: text/event-stream` 时走 SSE |
| `DELETE /mcp` | 结束当前 `Mcp-Session-Id` |
| `GET /mcp` | 建立 SSE 通知流 |

- 支持 `initialize`、`ping`、`tools/list`、`tools/call`
- 支持 `resources/list`、`resources/templates/list`、`resources/read`
- 支持 `resources/subscribe`、`resources/unsubscribe`，订阅变更用 `notifications/resources/updated` 推送
- 支持 `prompts/list`、`prompts/get`
- 支持 `completion/complete`、`logging/setLevel`
- 请求带 `MCP-Protocol-Version` 时必须是 `protocol.versions` 中的值，否则返回 400；不带头时放行
- 工具可实现 `OutputSchemaAwareInterface`，`tools/list` 会带上 `outputSchema`
- 单条响应超过 `max_response_size` 返回 `-32004`（工具结果是转成 `isError` 的工具错误）
- 进程退出前会主动关闭所有 SSE 流，客户端不必等心跳超时；`DELETE /mcp` 结束会话时也会关闭该会话已建立的 SSE 流
- 通知类请求返回 202 且无响应体
- 工具名必须匹配 `[A-Za-z0-9_-]{1,64}`
- 资源 URI 不存在返回 `-32002`，未知工具/提示词返回 `-32602`
- 工具执行异常会转成 `isError: true` 的工具结果，协议错误返回 JSON-RPC error
- `initialize` 始终签发 `Mcp-Session-Id`；订阅、`logging/setLevel`、`GET /mcp`、`DELETE /mcp` 只认服务端签发的标识，伪造或过期的标识返回 `-32600`
- `session.driver = none` 时会话只存在当前进程，不校验普通 JSON-RPC 请求的会话；`memory` 或 `cache` 时所有请求都校验 `Mcp-Session-Id`
- `session.driver = cache` 时使用缓存共享会话，适合多 worker
- 会话驱动对 stdio 同样生效：`mcp:serve` 会在同一条连接内自动复用 `initialize` 签发的会话，连接结束后清理
- `memory` 驱动的单进程会话数超过 `session.max`（默认 `10000`）时，`initialize` 返回 `-32005`；`cache` 驱动的容量由缓存自身控制
- SSE 流数量超过 `sse.max_streams_per_session`（默认 `4`）或 `sse.max_streams`（默认 `1000`）时，`GET /mcp` 返回 `429`
- `auth.mode = token` 时校验 `Authorization: Bearer <token>`，支持自定义 header
- `auth.mode = signature` 时校验 HMAC 签名，见下方签名鉴权
- `rate_limit.enabled = true` 时按客户端地址限流，超限返回 429
- `POST` / `GET` / `DELETE` 都校验 `Origin`：不带 `Origin` 的非浏览器客户端放行，带 `Origin` 的请求必须命中 `origin.allow`，白名单为空即拒绝所有浏览器来源
- 对外暴露 MCP 端点时建议开启 `auth.mode` 与 `rate_limit.enabled`

### 签名鉴权

`auth.mode = signature` 使用 HMAC-SHA256 校验请求体，时间戳与请求体都会参与签名，避免重放和篡改。

签名串为：

```text
hex(hmac_sha256(timestamp . "\n" . body, signature_secret))
```

请求需带两个头（名称可通过 `signature_header`、`timestamp_header` 修改），可选带一个 nonce 头（名称通过 `nonce_header` 修改）：

| 请求头 | 说明 |
| --- | --- |
| `X-MCP-Timestamp` | Unix 秒级时间戳 |
| `X-MCP-Signature` | 签名值，可带 `sha256=` 前缀 |
| `X-MCP-Nonce` | 可选，单次使用的随机串（不超过 128 字节），启用重放防护 |

- `signature_window` 为允许的时间偏差（秒），默认 `300`，设为 `0` 表示不校验时间；此时带 nonce 的请求仍按固定 24 小时去重
- 校验失败返回 `401`，未配置 `signature_secret` 返回 `500`
- 签名只覆盖请求体；无请求体的方法（如 `DELETE /mcp`）按空请求体计算，即 `hex(hmac_sha256(timestamp . "\n", secret))`
- 带 `X-MCP-Nonce` 时签名串变为 `timestamp . "\n" . nonce . "\n" . body`，服务端在 `signature_window` 内按 nonce 去重，重复请求返回 `401`；有支持原子操作的缓存时跨 worker 共享去重记录，否则只在当前进程内去重
- 不带 `X-MCP-Nonce` 的请求按原算法校验以保持兼容，但不具备重放防护；有副作用的 `tools/call` 建议客户端始终带 nonce

### 限流

`rate_limit.enabled = true` 时按固定窗口计数，`max` 是每个 `window` 秒允许的请求数。

- 计数键默认为 `remote_addr`，有缓存时跨 worker 共享计数
- 反向代理后配置 `trusted_proxies`（IP 或 CIDR）与 `client_ip_header`：仅当 `remote_addr` 命中可信代理时才读取该头，并从右向左跳过可信代理取第一个非可信客户端 IP；不配置时忽略转发头，避免客户端伪造
- `store` 为空时使用默认缓存，缓存不可用时自动退化为进程内计数
- 使用不支持原子操作的自定义缓存时，限流退化为单 worker（进程内）计数
- 超限返回 `429`，`Retry-After` 为窗口长度，错误码为 `-32003`
- 限流中间件在鉴权之前执行，避免无效签名反复消耗鉴权开销

### 日志与事件

`McpProtocol` 会通过容器里的 `Psr\Log\LoggerInterface` 和 `Psr\EventDispatcher\EventDispatcherInterface` 输出观测数据，两者都缺失时静默跳过。

| 事件 | 字段 | 触发时机 |
| --- | --- | --- |
| `McpServerRequestEvent` | `method`、`id`、`sessionId`、`duration`、`success` | 带 `id` 的 JSON-RPC 请求完成 |
| `McpServerToolEvent` | `tool`、`duration`、`isError` | 工具调用完成，包含失败 |
| `McpSessionEvent` | `sessionId`、`action` | 会话 `created` / `closed` |

- 成功请求写 `debug` 日志，失败的请求与工具写 `warning` 日志
- 通知类请求（无 `id`）不派发 `McpServerRequestEvent`，也不计入耗时
- 工具执行异常仍按协议转成 `isError: true` 的工具结果，事件里 `isError` 为 `true`

### 资源订阅与变更推送

`capabilities.resources.subscribe` 为 `true`，客户端可以订阅具体资源，资源变化时服务端主动推送：

```php
// 客户端：订阅后通过 GET /mcp 的 SSE 流接收通知
[
    'jsonrpc' => '2.0',
    'id' => 1,
    'method' => 'resources/subscribe',
    'params' => ['uri' => 'file:///readme'],
]
```

```php
// 服务端：资源变化时推送 notifications/resources/updated，返回实际推送的会话数
$protocol->notifyResourceUpdated('file:///readme');
```

- 订阅按会话隔离：按 `initialize` 返回的 `Mcp-Session-Id` 记录，结束（`DELETE /mcp`）时自动清空
- 必须带服务端签发的 `Mcp-Session-Id`，自报或已结束的标识订阅返回 `-32600`
- 订阅不存在的 URI 返回 `-32002`，缺 `uri` 返回 `-32602`
- 只推送给订阅了该 URI 的会话；未订阅的会话收不到
- 客户端需要保持 `GET /mcp` 的 SSE 长连接，HTTP 单次 POST 无法接收服务端通知

> 订阅表在进程内，与 SSE 订阅表一致：跨 worker 推送需要额外的 pub/sub。

### 补全、日志与结构化输出

提示词参数与资源模板变量可以注册补全回调，`completion/complete` 会按前缀过滤候选（忽略大小写，单次最多 100 条，超出时返回 `total` 与 `hasMore`）：

```php
new PromptDefinition(
    'greet',
    'Greet a person.',
    [['name' => 'name', 'required' => true]],
    fn (array $arguments): PromptResult => PromptResult::user('Hello ' . $arguments['name']),
    static fn (string $argument, string $value): array => ['Ada', 'Alan', 'Bob'],
);

new ResourceTemplate(
    'file:///logs/{name}',
    'Logs',
    'Log files.',
    'text/plain',
    static fn (string $argument, string $value): array => ['app.log', 'worker.log'],
);
```

没有注册回调的提示词或资源返回空候选列表。

日志级别由 `logging/setLevel` 按会话记录，推送日志用：

```php
$protocol->notifyLogMessage('info', ['message' => 'order created'], $sessionId);
$protocol->loggingLevel($sessionId);   // 未设置时为 null
```

工具要实现结构化输出时实现 `OutputSchemaAwareInterface`：

```php
class OrderTool implements McpToolHandlerInterface, OutputSchemaAwareInterface
{
    public function outputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['status' => ['type' => 'string']]];
    }
}
```

列表在运行期变化时可以主动通知客户端，`capabilities` 里三个 `listChanged` 都已为 `true`：

```php
$protocol->notifyToolsListChanged();                  // 不传会话即广播给所有会话
$protocol->notifyResourcesListChanged($sessionId);
$protocol->notifyPromptsListChanged();
```

### 反向请求（roots / sampling / elicitation）

服务端需要向客户端发起请求时，注入 `McpClientRequesterInterface`：

```php
use Larmias\Ai\Mcp\Server\Contracts\McpClientRequesterInterface;
use Larmias\Ai\Mcp\Server\Contracts\ContextualToolHandlerInterface;
use Larmias\Ai\Mcp\Server\Protocol\RequestContext;

class SummarizeTool implements ContextualToolHandlerInterface
{
    public function __construct(private McpClientRequesterInterface $client)
    {
    }

    public function handleWithContext(array $arguments, RequestContext $context): mixed
    {
        // 让客户端用自己的模型总结一段内容
        $reply = $this->client->sample($context->sessionId, [
            'messages' => [[
                'role' => 'user',
                'content' => ['type' => 'text', 'text' => (string) $arguments['text']],
            ]],
            'maxTokens' => 256,
        ]);

        return $reply['content']['text'] ?? '';
    }

    // name() / description() / schema() / handle() 略
}
```

- `roots()`、`sample()`、`elicit()` 同步等待，超时抛 `AiException`
- `send()` + `await()` 可以拆开发送与等待
- `RequestContext::$sessionId` 是要发往的会话；无会话时无法定位客户端，会直接抛 `AiException`
- 等待秒数由 `client_request_timeout` 控制，默认 `30`

> 限制：反向请求需要协程 worker 才能让出执行权，非协程环境会直接超时；客户端回包必须落在同一个 worker；stdio 传输没有反向通道。

### stdio 运行

```bash
php bin/larmias mcp:serve
```

- 从 STDIN 逐行读取 JSON-RPC，向 STDOUT 逐行输出响应
- 日志写 STDERR，不污染协议输出
- 适合 Claude Desktop 等本地客户端

### SSE、进度与取消

- `GET /mcp` 建立 SSE 流，用于服务端通知；`sse.enabled` 控制开关
- `POST /mcp` 带 `Accept: text/event-stream` 时，工具调用结果与进度以 SSE 返回；批量请求按每条响应单独发送一个事件
- 请求参数 `_meta.progressToken` 存在时，工具可通过 `RequestContext::report()` 发送 `notifications/progress`
- 工具实现 `ContextualToolHandlerInterface` 后可拿到 `RequestContext`，用 `isCancelled()` 检查取消标记
- 客户端发送 `notifications/cancelled`（带 `requestId`）时，取消标记会匹配到对应请求
- SSE 长连接按 `keep_alive` 发送心跳，`max_stream_seconds` 控制最长存活时间

### 当前限制

- SSE 订阅表是单 worker 内存实现，跨 worker 推送需要额外的 pub/sub
- 会话开启时 POST 走 JSON，避免在流式响应前无法写回新的 `Mcp-Session-Id`
- 取消是协作式的，工具 handler 必须主动检查 `isCancelled()`
