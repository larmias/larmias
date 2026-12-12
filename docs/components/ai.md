# AI

Larmias 的 AI 组件基于 [neuron-ai](https://github.com/inspector-apm/neuron-ai) 4.x 做了薄封装：复用它的模型提供者、Agent、RAG 与 Workflow 能力，把 HTTP 传输接到框架自身的协程引擎上，使大模型调用不再阻塞 worker 的事件循环。

## 主要特性

- 统一配置多种模型提供者，支持 neuron 内置别名与任意提供者类名
- `chat()` / `stream()` 同步与流式调用，消息格式兼容 neuron
- HTTP 通道自动选择：引擎内走框架协程客户端，普通 CLI 回退到 curl
- Agent：工具调用、技能（Toolkit）、会话记忆与列表、历史与用量、结构化输出、长会话压缩、工具按需加载、SSE 事件映射、运行事件与中止、外部工具结果、提示词缓存、人工审批；另有 HTTP 重试、运行日志与工具结果截断
- RAG：嵌入与向量库装配、Markdown 索引、增量更新
- Workflow：固定节点图、运行状态持久化、失败重试、中断恢复
- Bot：企业微信智能机器人长连接接入，支持流式回复与模板卡片，见 [智能机器人](/components/bot)

## 安装与配置

```bash
composer require larmias/ai
```

要求 PHP 8.1 及以上，组件会自动注册 `AiServiceProvider`。发布配置文件：

```bash
php bin/larmias vendor:publish
```

也可以直接新建 `config/ai.php`。完整结构如下（各段详情见后续页面）：

```php
use Larmias\Ai\Agent\Memory\CacheMessageStore;
use Larmias\Ai\Agent\Memory\DatabaseMessageStore;
use Larmias\Ai\Agent\Persistence\CachePersistence;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\Persistence\FilePersistence;

return [
    // 默认提供者，对应 providers 中的键名
    'default' => env('AI_PROVIDER', 'deepseek'),

    'providers' => [
        'deepseek' => [
            'driver' => \NeuronAI\Providers\Deepseek\Deepseek::class,
            'key' => env('DEEPSEEK_API_KEY', ''),
            'model' => env('DEEPSEEK_MODEL', 'deepseek-chat'),
            'parameters' => [],
        ],
        'openai' => [
            'driver' => \NeuronAI\Providers\OpenAI\OpenAI::class,
            'key' => env('OPENAI_API_KEY', ''),
            'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        ],
        'ollama' => [
            'driver' => \NeuronAI\Providers\Ollama\Ollama::class,
            'url' => env('OLLAMA_URL', 'http://127.0.0.1:11434/api'),
            'model' => env('OLLAMA_MODEL', 'qwen2.5'),
        ],
    ],

    // HTTP 传输
    'http' => [
        'client' => env('AI_HTTP_CLIENT', 'auto'), // auto|larmias|native|guzzle|curl
        'headers' => [],
        'timeout' => (float) env('AI_HTTP_TIMEOUT', '120'),
        'connect_timeout' => (float) env('AI_HTTP_CONNECT_TIMEOUT', '10'),
        'retry' => [
            'times' => 0,              // 首次失败后的重试次数，0 表示关闭
            'delay' => 0.5,
            'max_delay' => 8,
            'statuses' => [429, 500, 502, 503, 504],
        ],
    ],

    // 运行日志：容器存在 LoggerInterface 时生效
    'logging' => ['enabled' => true, 'level' => 'debug'],

    // 工具结果截断：0 表示不限制
    'tools' => ['result_max_chars' => 0],

    'agents' => [
        // 'support' => [
        //     'class' => \App\Ai\SupportAgent::class,
        //     'provider' => 'deepseek',
        //     'memory' => 'cache',
        //     'thread' => 'user_id',
        //     'context_window' => 32000,
        //     'history_trim_ratio' => 0.7,
        //     'tool_max_runs' => 10,
        //     'max_steps' => 20,
        //     'lease_timeout' => 600,
        //     'instructions' => null,
        //     'output_class' => null,      // 结构化输出的默认 DTO
        //     'instructions_cache' => false,   // 系统提示词启用提供者缓存
        //     'summarize' => ['max_tokens' => 50000, 'messages_to_keep' => 5],
        //     'tool_search' => ['top_n' => 5, 'pool' => [\App\Ai\Tools\ReportTool::class]],
        //     'persistence' => 'cache',
        // ],
    ],

    'rag' => [
        'embeddings' => [
            'default' => env('AI_EMBEDDINGS', 'bailian'),
            'providers' => [
                'bailian' => [
                    'driver' => 'openai-like',
                    'base_uri' => env('AI_EMBEDDINGS_BASE_URI', 'https://dashscope.aliyuncs.com/compatible-mode/v1'),
                    'key' => env('AI_EMBEDDINGS_KEY', ''),
                    'model' => env('AI_EMBEDDINGS_MODEL', 'text-embedding-v4'),
                    'dimensions' => 1024,
                    'batch' => 10,
                ],
            ],
        ],
        'stores' => [
            'default' => env('AI_RAG_STORE', 'local'),
            'local' => ['driver' => 'file', 'directory' => null, 'name' => 'docs', 'top_k' => 6],
            'memory' => ['driver' => 'memory', 'top_k' => 4],
        ],
    ],

    'skills' => [
        // 'report' => [
        //     'toolkit' => \App\Ai\Skills\ReportToolkit::class,
        //     'agents' => ['report', 'support'],
        // ],
    ],

    'memory' => [
        'default' => env('AI_MEMORY', 'cache'),
        'stores' => [
            'memory' => ['driver' => InMemoryMessageStore::class],
            'cache' => [
                'driver' => CacheMessageStore::class,
                'store' => env('AI_MEMORY_STORE'),
                'prefix' => 'ai:chat:',
                'ttl' => (int) env('AI_MEMORY_TTL', '604800'),
                'index' => ['enabled' => false, 'prefix' => 'ai:threads:', 'max' => 200],
            ],
            'database' => [
                'driver' => DatabaseMessageStore::class,
                'connection' => null,
                'table' => 'ai_chat_messages',
            ],
        ],
    ],

    'workflow' => [
        'persistence' => env('AI_WORKFLOW_PERSISTENCE', 'cache'),
        'definitions' => [
            // 'report' => [
            //     'class' => \App\Ai\ReportWorkflow::class,
            //     'persistence' => 'cache',
            //     'run' => 'report_id',
            // ],
        ],
        'stores' => [
            'memory' => ['driver' => InMemoryPersistence::class],
            'cache' => [
                'driver' => CachePersistence::class,
                'store' => env('AI_MEMORY_STORE'),
                'prefix' => 'ai:flow:',
                'ttl' => (int) env('AI_WORKFLOW_TTL', '604800'),
            ],
            'file' => ['driver' => FilePersistence::class, 'directory' => null],
        ],
    ],
];
```

## 基础对话

```php
use Larmias\Ai\Facade\Ai;

$message = Ai::chat('用一句话介绍 Swoole');
echo $message->getContent();
```

指定提供者：

```php
$message = Ai::chat('你好', 'ollama');
```

传入消息数组构造多轮对话：

```php
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\UserMessage;

$message = Ai::chat([
    new UserMessage('PHP 的协程是什么？'),
    new AssistantMessage('协程是用户态的轻量级线程……'),
    new UserMessage('那它和线程有什么区别？'),
]);
```

`chat()` 接受字符串、单个 `Message` 或消息数组；字符串会自动包装成 `UserMessage`。

## 流式输出

```php
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;

foreach (Ai::stream('写一首关于秋天的短诗') as $chunk) {
    if ($chunk instanceof TextChunk) {
        echo $chunk->content;
        flush();
    }
}
```

`stream()` 返回生成器：过程中产出 `TextChunk`、`ReasoningChunk` 等分片，返回值是 `ProviderResponse`，可拿到完整消息与用量：

```php
$generator = Ai::stream('你好');
foreach ($generator as $chunk) {
    // 分片处理
}

/** @var \NeuronAI\Providers\ProviderResponse $response */
$response = $generator->getReturn();
$message = $response->message();
```

## 直接使用提供者

封装层不隐藏 neuron 的 API，取到提供者后即可使用它的全部特性：

```php
$provider = Ai::provider('deepseek');

$provider->systemPrompt('你是一位严谨的 PHP 架构师');

$response = $provider->chat(new \NeuronAI\Chat\Messages\UserMessage('如何设计一个任务队列？'));

echo $response->message()->getContent();
```

每次调用 `Ai::provider()` 都创建独立实例，需要连续配置提示词、工具并发送请求时请保存该实例。

## HTTP 客户端

`http.client` 决定模型请求走哪条通道：

| 取值 | 实现 | 说明 |
| --- | --- | --- |
| `auto` | 按环境选择 | 同时具备事件循环、客户端组件与 Channel 支持时用 `larmias`，否则用 `curl` |
| `larmias` / `native` | 框架 `Client\HttpClient` | 走协程与事件循环，流式不阻塞其他请求；环境不支持时抛 `AiException` |
| `guzzle` | neuron 的 Guzzle 客户端 | 存在框架协程处理器时自动挂载，非流式 |
| `curl` | neuron 的 Curl 客户端 | 同步阻塞，但支持增量流式读取 |

`auto` 在启动引擎（Swoole / WorkerMan）后通常走 `larmias`，这是推荐配置。独立 CLI 脚本、未启动引擎的单元测试中会回退到 `curl`：流式依然可用，但会阻塞整个进程。

`http.headers` 会作为默认请求头传给所有 HTTP 通道；`http.timeout` 与 `http.connect_timeout` 同时作用于各实现。

### 重试与退避

`http.retry` 只作用于非流式请求（流式响应一旦开始输出就无法安全重放）：

```php
'http' => [
    'retry' => [
        'times' => 2,        // 首次失败后的重试次数，0 表示关闭
        'delay' => 0.5,      // 首次退避秒数，之后按 2 的幂增长
        'max_delay' => 8,
        'statuses' => [429, 500, 502, 503, 504],
        'methods' => ['GET', 'PUT', 'DELETE'],  // 只重试这些方法
        'budget' => 0,       // 单次请求的总等待预算（秒），0 表示不限制
    ],
],
```

无响应的网络错误同样会重试；不在 `statuses` 里的 4xx 直接抛出。事件循环内用定时器休眠，纯 CLI 退化为进程内等待。

- 默认只重试幂等方法：`POST` 在「已发出但响应丢失」时重试会让副作用重演（模型重复计费、工具重复执行），需要时把 `POST` 加进 `methods`
- 上游返回 `Retry-After`（秒或 HTTP 日期）时按它的指示等待，忽略指数退避
- `budget` 用尽后不再重试，避免多次重试把等待叠加得很长
- MCP 传输始终不重试：JSON-RPC 的 `tools/call` 重复执行会产生副作用

## 运行日志

容器存在 `Psr\Log\LoggerInterface` 时，Agent 会把 neuron 的可观测事件与每次运行摘要写入日志：

```php
'logging' => [
    'enabled' => true,
    'level' => 'debug',
],
```

包含工具调用、推理耗时、schema 生成，以及 `agent.run.finished`（线程、耗时、token 用量、是否中断）。

> 日志上下文来自 neuron 事件，`debug` 级别可能包含提示词与工具入参；生产环境建议改为 `info`，或在 Logger 里做脱敏。

## 自定义提供者

`driver` 可以是内置别名，也可以是完整类名：

```php
'anthropic' => [
    'driver' => \NeuronAI\Providers\Anthropic\Anthropic::class,
    'key' => env('ANTHROPIC_API_KEY'),
    'model' => 'claude-sonnet-4-5',
    'max_tokens' => 4096,
],
```

内置别名：`openai`、`openai-responses`、`deepseek`、`anthropic`、`gemini`、`ollama`、`mistral`、`cohere`、`huggingface`、`zai`、`xai`、`grok`、`dashscope`。

构造参数按**名称**与配置键匹配，匹配时忽略大小写与下划线，因此 `base_uri` 与 `baseUri` 等价：

```php
'local' => [
    'driver' => \NeuronAI\Providers\OpenAILike::class,
    'base_uri' => 'http://127.0.0.1:8000/v1',
    'key' => 'local',
    'model' => 'qwen2.5-7b-instruct',
],
```

框架会把 HTTP 客户端自动注入到提供者构造函数中 `HttpClientInterface` 类型的参数，无需手动传入；缺少必填配置键会抛出 `AiException`。

## 门面 API

| 方法 | 说明 |
| --- | --- |
| `Ai::provider(?string $name = null)` | 创建模型提供者实例 |
| `Ai::chat($messages, ?string $name = null)` | 发送对话，返回 `Message` |
| `Ai::stream($messages, ?string $name = null)` | 流式对话，返回生成器 |
| `Ai::getConfig(?string $key = null, mixed $default = null)` | 读取 `ai` 配置 |
| `Ai::agent(string $agent, ?string $threadId = null)` | 装配 Agent（别名或类名） |
| `Ai::history(string $agent, string $threadId, ?int $limit = null, ?string $before = null)` | 读取线程历史，可向前翻页 |
| `Ai::clear(string $agent, string $threadId)` | 清空会话并放弃挂起运行 |
| `Ai::usage(string $agent, string $threadId)` | 线程累计 token 用量 |
| `Ai::threads(string $agent, ?int $limit = null)` | 会话列表，按最近活跃时间倒序 |
| `Ai::forgetThread(string $agent, string $threadId)` | 删除会话及其索引 |
| `Ai::structured(string $agent, $messages, ?string $class = null, int $maxRetries = 1, ?string $threadId = null)` | 结构化输出到 DTO |
| `Ai::status(string $agent, string $threadId)` | 当前运行快照，无运行时返回 `null` |
| `Ai::abandon(string $agent, string $threadId)` | 丢弃当前运行 |
| `Ai::workflow(string $workflow, ?string $runId = null)` | 装配 Workflow（别名或类名） |
| `Ai::pending(string $agent, string $threadId)` | 列出待审批动作 |
| `Ai::approve(string $agent, string $threadId)` | 通过全部待审动作 |
| `Ai::reject(string $agent, string $threadId, ?string $reason = null)` | 驳回全部待审动作 |
| `Ai::decide(string $agent, string $threadId, array $decisions)` | 按动作 ID 逐个决定 |
| `Ai::pendingToolResults(string $agent, string $threadId)` | 列出等待外部结果的工具调用 |
| `Ai::submitToolResults(string $agent, string $threadId, array $results)` | 回填外部工具结果并继续 |
| `Ai::submitToolResultsStream(string $agent, string $threadId, array $results)` | 回填外部工具结果并流式继续 |

## 更多

- [Agent：工具、技能、会话与审批](/components/ai/agent)
- [MCP：外部工具服务与配置](/components/ai/mcp)
- [RAG：嵌入、向量库与索引](/components/ai/rag)
- [Workflow：节点图与运行恢复](/components/ai/workflow)

## 注意事项

- 配置错误、未注册提供者、不支持的驱动等都会抛出 `Larmias\Ai\Exceptions\AiException`。
- Agent 与 Workflow 实例都持有单次执行状态，每次调用 `Ai::agent()` / `Ai::workflow()` 都会新建，**不要缓存复用**。
- 流式请求每个都使用独立连接，请求结束后由框架客户端关闭，不与其他请求共享。
