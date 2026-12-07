# AI

Larmias 的 AI 组件基于 [neuron-ai](https://github.com/inspector-apm/neuron-ai) 4.x 做了薄封装：复用它的模型提供者（以及后续的 Agent、RAG 能力），把 HTTP 传输接到框架自身的协程引擎上，使大模型调用不再阻塞 worker 的事件循环。

## 安装与配置

### 安装

```bash
composer require larmias/ai
```

### 发布配置

```bash
php bin/larmias vendor:publish
```

也可以直接新建 `config/ai.php`：

```php
return [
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

    'http' => [
        'client' => env('AI_HTTP_CLIENT', 'auto'),
        'timeout' => (float)env('AI_HTTP_TIMEOUT', '120'),
        'connect_timeout' => (float)env('AI_HTTP_CONNECT_TIMEOUT', '10'),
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

传入完整的消息数组以构造多轮对话：

```php
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\UserMessage;

$message = Ai::chat([
    new UserMessage('PHP 的协程是什么？'),
    new AssistantMessage('协程是用户态的轻量级线程……'),
    new UserMessage('那它和线程有什么区别？'),
]);
```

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

`stream()` 返回的是 neuron 的生成器：过程中产出 `TextChunk`、`ReasoningChunk` 等分片，生成器的返回值是 `ProviderResponse`，携带完整消息与用量信息。

```php
$generator = Ai::stream('你好');

foreach ($generator as $chunk) {
    // 分片处理
}

/** @var \NeuronAI\Providers\ProviderResponse $response */
$response = $generator->getReturn();
$message = $response->message();
```

## 直接使用 neuron 的能力

封装层不隐藏 neuron 的 API，取到提供者后即可使用它的全部特性：

```php
$provider = Ai::provider('deepseek');

$provider->systemPrompt('你是一位严谨的 PHP 架构师');

$response = $provider->chat(new \NeuronAI\Chat\Messages\UserMessage('如何设计一个任务队列？'));

echo $response->message()->getContent();
```

## HTTP 客户端

`http.client` 决定模型请求走哪条通道：

| 取值 | 实现 | 说明 |
| --- | --- | --- |
| `auto` | 按环境选择 | 绑定了事件循环时用 `larmias`，否则用 `curl` |
| `larmias` | 框架 `Client\HttpClient` | 走协程与事件循环，流式不阻塞其他请求 |
| `guzzle` | neuron 的 Guzzle 客户端 | 存在框架协程处理器时自动挂载，非流式 |
| `curl` | neuron 的 Curl 客户端 | 同步阻塞，但支持增量流式读取 |

`auto` 在启动引擎（Swoole / WorkerMan）后必然走 `larmias`，这是推荐配置。独立 CLI 脚本、未启动引擎的单元测试中会回退到 `curl`：流式依然可用，但会阻塞整个进程。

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

内置别名：`openai`、`openai-responses`、`deepseek`、`anthropic`、`gemini`、`ollama`、`mistral`、`cohere`、`huggingface`、`zai`、`grok`、`dashscope`。

构造参数按**名称**与配置键匹配，`base_uri` 与 `baseUri` 两种写法等价，因此任何 neuron 提供者都能直接接入，无需额外适配代码：

```php
'local' => [
    'driver' => \NeuronAI\Providers\OpenAILike::class,
    'base_uri' => 'http://127.0.0.1:8000/v1',
    'key' => 'local',
    'model' => 'qwen2.5-7b-instruct',
],
```

框架的 HTTP 客户端由工厂自动注入到提供者构造函数末尾的 `httpClient` 参数，无需手动传入。

## Agent

Agent 在提供者之上接管了工具调用循环与会话记忆，框架负责提供者、工具、存储和线程的装配。

### 定义一个 Agent

```php
namespace App\Ai;

use Larmias\Ai\Agent\Agent;

class SupportAgent extends Agent
{
    protected function instructions(): string
    {
        return '你是订单客服，回答前先查询订单状态。';
    }

    protected function tools(): array
    {
        return [OrderQueryTool::class];
    }
}
```

### 调用

```php
use Larmias\Ai\Facade\Ai;
use NeuronAI\Chat\Messages\UserMessage;

$agent = Ai::agent(SupportAgent::class, threadId: 'user:42');

$message = $agent->chat(new UserMessage('我的订单到哪了？'))->getMessage();

echo $message?->getContent();
```

`Ai::agent()` 的第一个参数可以是类名，也可以是 `config/ai.php` 中 `agents` 的别名：

```php
'agents' => [
    'support' => [
        'class' => \App\Ai\SupportAgent::class,
        'provider' => 'deepseek',   // 默认取 ai.default
        'memory' => 'cache',        // 默认取 ai.memory.default
        'thread' => 'user_id',      // 从 Context 读取线程标识的字段
        'context_window' => 32000,
        'tool_max_runs' => 10,
        'instructions' => null,     // 非空时覆盖类里的提示词
    ],
],
```

### 工具

工具继承 `Larmias\Ai\Agent\Tools\Tool`，可以像普通类一样注入依赖，解析过程走容器：

```php
namespace App\Ai\Tools;

use Larmias\Ai\Agent\Tools\Tool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;

class OrderQueryTool extends Tool
{
    protected string $name = 'order_query';

    protected ?string $description = '根据订单号查询订单状态';

    public function __construct(protected OrderRepository $orders)
    {
    }

    protected function properties(): array
    {
        return [
            ToolProperty::make(
                name: 'order_no',
                type: PropertyType::STRING,
                description: '订单号',
                required: true,
            ),
        ];
    }

    public function __invoke(string $order_no): string
    {
        return json_encode($this->orders->find($order_no)?->toArray() ?? []);
    }
}
```

`tools()` 里也可以直接返回工具实例或 `Toolkit`。工具抛出的异常会被 neuron 转成工具结果回填给模型，不会中断整次请求；单个工具的单次会话调用上限由 `tool_max_runs` 控制。

### 技能

技能就是 neuron 的 `Toolkit`：**一组工具 + 一段指南**。指南会在每次执行时拼进系统提示词，让模型知道这批工具该怎么配合使用。适合把「报表」「工单」这类成套能力打包，在多个 Agent 之间复用。

```php
namespace App\Ai\Skills;

use NeuronAI\Tools\Toolkits\AbstractToolkit;

class ReportToolkit extends AbstractToolkit
{
    public function guidelines(): ?string
    {
        return '生成报表时先用 chart 画图，再附 csv 导出链接；金额统一保留两位小数。';
    }

    public function provide(): array
    {
        return [new ChartTool(), new CsvTool()];
    }
}
```

定义好之后在配置里注册，两种声明方式可以混用：

```php
'skills' => [
    'report' => [
        'toolkit' => \App\Ai\Skills\ReportToolkit::class,
        'agents' => ['report', 'support'],   // 技能侧声明：挂给哪些 Agent，'*' 表示全部
    ],
],

'agents' => [
    'report' => [
        'class' => \App\Ai\ReportAgent::class,
        'skills' => ['report'],              // Agent 侧声明：要挂哪些技能
    ],
],
```

两处都写只会挂载一次。技能实例按 Agent 装配时新建，因此工具可以正常使用构造注入。

几点边界：

- `ai.skills.{名称}` 必须先定义，Agent 侧只写名字而不注册会直接抛错。
- `toolkit` 必须是 `ToolkitInterface` 的实现，否则装配时报错。
- 工具仍然是**全量注册**的：技能多了以后，工具表与指南会固定占用 token，目前没有按需加载。
- 技能只是工具包，不携带额外文档；需要长文参考资料时另想办法。

### 会话与线程

线程标识的解析优先级：显式传入 > `agents.{别名}.thread` 指定的 Context 字段 > `Context` 中的 `ai.thread_id` > 随机生成。

会话默认存到框架缓存（`ai.memory.default` 为 `cache`），可以跨 worker 共享；需要进程内临时会话时改为 `memory`：

```php
'memory' => [
    'default' => 'cache',
    'stores' => [
        'memory' => ['driver' => \NeuronAI\Chat\History\InMemoryMessageStore::class],
        'cache' => [
            'driver' => \Larmias\Ai\Agent\Memory\CacheMessageStore::class,
            'store' => null,        // 空则使用默认缓存实例
            'prefix' => 'ai:chat:',
            'ttl' => 604800,
        ],
        'database' => [
            'driver' => \Larmias\Ai\Agent\Memory\DatabaseMessageStore::class,
            'connection' => null,   // 空则使用默认数据库连接
            'table' => 'ai_chat_messages',
        ],
    ],
],
```

**三种后端怎么选**：

| 后端 | 适用场景 | 并发安全 | 注意 |
| --- | --- | --- | --- |
| `memory` | 单元测试、单次请求内的临时对话 | — | 进程内有效，切 worker 即丢 |
| `cache` | 生产默认，Redis 时天然跨机 | 依赖原子比较并交换 | File、Memory 和 Redis 驱动支持 |
| `database` | 需要审计、按线程查询、长期留存 | 唯一键 + 自增主键 | 需先建表 |

缓存驱动按线程比较并交换消息索引。消息 ID 用于去重，每条消息保留独立到期时间。归档按写入顺序标记仍活跃的消息，每条消息独立过期。

自定义缓存驱动需实现 `AtomicStringStoreInterface`。

`database` 后端把消息顺序交给表主键，`(thread_id, message_id)` 唯一键保证追加幂等。建表语句随包提供，按数据库类型选择：

- MySQL：`publish/sql/ai_chat_messages.mysql.sql`
- SQLite：`publish/sql/ai_chat_messages.sqlite.sql`

```sql
CREATE TABLE `ai_chat_messages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `thread_id` VARCHAR(191) NOT NULL,
  `message_id` VARCHAR(64) NOT NULL,
  `role` VARCHAR(32) NOT NULL,
  `payload` MEDIUMTEXT NOT NULL,
  `archived` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_thread_message` (`thread_id`, `message_id`),
  KEY `idx_thread_archived` (`thread_id`, `archived`, `id`)
);
```

`payload` 存 `Message::jsonSerialize()` 的 JSON，结构由 neuron 维护，升级依赖后按需回放校验。数据库后端不设 TTL，留存策略由业务侧清理任务决定。

### 流式

```php
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;

foreach (Ai::agent('support', 'user:42')->stream(new UserMessage('继续')) as $chunk) {
    if ($chunk instanceof TextChunk) {
        echo $chunk->content;
        flush();
    }
}
```

生成器的返回值是 `AgentState`，包含本轮完整消息与执行过程：

```php
$generator = Ai::agent('support', 'user:42')->stream(new UserMessage('继续'));

foreach ($generator as $chunk) {
    // 文本分片、工具事件等
}

$state = $generator->getReturn();
$message = $state->getMessage();
$steps = $state->getSteps();   // 本轮的消息轨迹
```

### 事件

容器中存在 `Psr\EventDispatcher\EventDispatcherInterface` 时，Agent 会被自动挂上事件分发器，neuron 的工具调用与推理事件都能被框架监听器接收：

```php
$dispatcher->on(\NeuronAI\Agent\Observability\ToolCalled::class, function ($event) {
    // 记录工具调用耗时与参数
});
```

### 人工审批

敏感工具可以要求人工确认：在工具里声明 `approvalPolicy()`，返回 `true` 或审批理由字符串。

```php
class RefundTool extends Tool
{
    protected string $name = 'refund_order';

    protected function approvalPolicy(): bool|string
    {
        return '退款会直接产生资金损失，需要人工确认';
    }
}
```

首次调用会让运行暂停，`chat()` 返回的状态是中断状态，此时不会有最终答案：

```php
use Larmias\Ai\Facade\Ai;

$state = Ai::agent('support', 'user:42')->chat(new UserMessage('把这笔订单退款'));

if ($state->isInterrupted()) {
    foreach (Ai::pending('support', 'user:42') as $action) {
        // 渲染给审批人：$action->id、$action->name、$action->reason、$action->inputs
        echo $action->name, ': ', $action->reason, PHP_EOL;
    }
}
```

审批人决定之后，在任意后续请求里提交决定并继续执行：

```php
// 全部通过
$state = Ai::approve('support', 'user:42');

// 全部驳回，可以带原因，原因会作为工具结果回填给模型
$state = Ai::reject('support', 'user:42', '金额超过 1000，请走人工客服');

// 逐个决定：动作 id => approve | reject | ['reject', 原因]
$state = Ai::decide('support', 'user:42', [
    'call_abc' => 'approve',
    'call_def' => ['reject', '信息不全'],
]);

echo $state->getMessage()?->getContent();
```

驳回的动作不会执行，模型收到的是拒绝说明，因此能继续给出替代方案。需要边审批边流式输出时用 `decideStream()`，用法与 `stream()` 一致。

**审批能跨请求恢复的前提是两个存储都是共享的**：

```php
'workflow' => [
    'persistence' => 'cache',      // 暂停中的运行状态
    'stores' => [
        'cache' => [
            'driver' => \Larmias\Ai\Agent\Persistence\CachePersistence::class,
            'prefix' => 'ai:flow:',
            'ttl' => 604800,
        ],
        'file' => [
            'driver' => \NeuronAI\Workflow\Persistence\FilePersistence::class,
            'directory' => null,
        ],
    ],
],
```

`memory` 存储只存在于当前进程：会话用 `memory` 时调用 `pending()`/`approve()` 会直接抛错提示，而不是在恢复时出现难懂的消息序列异常。运行状态默认保留七天，可通过 `ttl` 调整。

## RAG

检索增强用的是 neuron 的 `RAG`——它和 `Agent` 是**平行继承**关系（都继承 neuron 的 Agent 基类，RAG 把检索节点插在推理之前）。因此框架提供了单独的基类 `RagAgent`，装配逻辑与 `Agent` 共用。

```php
use Larmias\Ai\Agent\RAG\RagAgent;

class DocsAgent extends RagAgent
{
    protected function instructions(): string
    {
        return '只根据检索到的资料回答，资料里没有就直说没有。';
    }
}
```

向量库与嵌入由 `AgentManager` 按配置注入，子类不用写任何装配代码：

```php
'agents' => [
    'docs' => [
        'class' => \App\Ai\DocsAgent::class,
        'provider' => 'deepseek',
        'memory' => 'cache',
        'store' => 'local',        // 引用 ai.rag.stores
        'embeddings' => 'bailian', // 引用 ai.rag.embeddings.providers
    ],
],
```

### 嵌入与向量库配置

```php
'rag' => [
    'embeddings' => [
        'default' => 'bailian',
        'providers' => [
            'bailian' => [
                'driver' => 'openai-like',
                'base_uri' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
                'key' => env('AI_EMBEDDINGS_KEY'),
                'model' => 'text-embedding-v4',
                'dimensions' => 1024,
                'batch' => 10,     // 百炼单请求最多 10 段，必须限制
            ],
            'ollama' => [
                'driver' => 'ollama',
                'url' => 'http://localhost:11434/api',
                'model' => 'bge-m3',
            ],
        ],
    ],

    'stores' => [
        'default' => 'local',
        'local' => ['driver' => 'file', 'directory' => null, 'name' => 'docs', 'top_k' => 6],
        'memory' => ['driver' => 'memory', 'top_k' => 4],
    ],
],
```

`batch` 会包一层 `BatchedEmbeddings`，把 neuron 固定 100 条的批量压到服务允许的范围。`driver` 也可以直接写实现接口的类名。

### 索引 Markdown

```php
use Larmias\Ai\Agent\RAG\MarkdownSplitter;
use Larmias\Ai\Agent\RAG\RagIndexer;

$indexer = new RagIndexer(
    store: $stores->make('local'),          // 与 Agent 用同一个库
    embeddings: $embeddings->make('bailian'),
    splitter: new MarkdownSplitter(600, 100),
    cache: $cache,                          // 传入缓存后哈希清单可跨进程复用
);

$stats = $indexer->indexDirectory(__DIR__ . '/docs');
// ['files' => 12, 'indexed' => 12, 'skipped' => 0, 'chunks' => 48]
```

每个文件按 `source_id` 记录内容哈希：未改动则跳过，改动则先删旧块再写入，因此重复执行不会产生重复召回。切块先按标题分节，再对超长小节按标点切断并保留重叠，每块带上所属标题。

### 边界

- `file` 向量库每次检索都会**全量读文件并逐条算余弦**，适合万级以内；再往上换 Qdrant / Elasticsearch。
- 只有余弦相似度，没有 rerank 与关键词混合检索；`PostProcessorInterface` 可挂自定义重排。
- 写入了标准元数据（`source_type`、`source_id`、`source_hash`、`chunk_index`、`title`），向量库的过滤校验依赖 `RagDocumentSchema`，自定义字段需自行声明 schema。
- **换嵌入模型必须全量重建索引**：维度不兼容，旧向量无法复用。

## Workflow

Agent 是一张固定形状的图（推理 → 工具 → 再推理），路径由模型决定。Workflow 把形状交给你：节点顺序写在代码里，适合需要固定流程、分阶段产出或跨天恢复的场景。

### 核心约定：一个事件对应一个节点

neuron 的图**按事件类型路由**——节点 `__invoke()` 的第一个参数类型就是它处理的事件。所以阶段之间要靠事件类衔接：

```php
use NeuronAI\Workflow\Events\Event;

final class Researched implements Event
{
    public function __construct(public readonly string $brief) {}
}
```

上游节点把结果放进事件返回，下游节点声明接收它，图就自动连起来了。

### 定义工作流

```php
use Larmias\Ai\Workflow\Nodes\AgentNode;
use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\WorkflowState;

final class ResearchNode extends AgentNode
{
    public function __invoke(StartEvent $event, WorkflowState $state): Researched
    {
        return new Researched($this->runAgent($event, $state));
    }
}

final class WriterNode extends AgentNode
{
    public function __invoke(Researched $event, WorkflowState $state): StopEvent
    {
        $this->runAgent($event, $state);

        return new StopEvent();
    }
}

final class ReportWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [
            new ResearchNode('researcher', '检索资料并输出要点'),
            new WriterNode('writer', '根据要点写报告'),
        ];
    }
}
```

`AgentNode` 做四件事：按名字取 Agent → 派生会话标识 → 把上游事件转成提问 → 把结果写进状态。

- 会话标识固定为 `"{运行标识}:{节点键}"`，节点键默认是类名去掉 `Node` 后的小写形式，可用第三个构造参数覆盖。同一节点重复执行能续上历史，也不会和别的节点串话。
- 上游事件的公开属性会被序列化成 JSON 作为提问；想让事件自己决定内容，实现 `Workflow\Contracts\WorkflowInput`。
- 结果写入 `agent_outputs.{节点键}`，同时更新 `last_output`。
- 节点内的 Agent 如果触发了工具审批，会直接抛错——人工卡点应该放在工作流层，不要混用。

### 运行与恢复

```php
use Larmias\Ai\Facade\Ai;

$workflow = Ai::workflow(ReportWorkflow::class, runId: 'report:42');

$state = $workflow->start(['topic' => '协程调度']);

echo $state->get('agent_outputs')['researcher'];
echo $state->get('last_output');

// 失败后重试：已完成的节点不会重跑
$state = Ai::workflow(ReportWorkflow::class, 'report:42')->retry();

// 暂停中的人工卡点
if ($workflow->isSuspended()) {
    $request = $workflow->pending();
    $state = $workflow->resume(['approved' => true]);
}
```

`retry()` 复用持久化里的步骤记录，只重跑失败的节点；这正是 Workflow 相比 Agent 循环的主要收益。

### 分支与纯逻辑节点

节点的返回类型可以是事件联合类型，运行时按条件返回不同事件，图会走到不同下游：

```php
final class GuardNode extends ClosureNode
{
    public function __invoke(Researched $event, WorkflowState $state): Approved|Rejected
    {
        return $this->apply($event, $state);   // 闭包里判断金额、权限等业务规则
    }
}
```

`ClosureNode` 只是把闭包挂到节点上的薄壳，规则判断不消耗模型调用。

### 配置

```php
'workflow' => [
    'persistence' => 'cache',

    'definitions' => [
        'report' => [
            'class' => \App\Ai\ReportWorkflow::class,
            'persistence' => 'cache',   // 默认取 ai.workflow.persistence
            'run' => 'report_id',       // 从 Context 取运行标识的字段名
        ],
    ],
],
```

`persistence` 与 `definitions` 都在 `ai.workflow` 下：单数的 `persistence` 是引擎的运行状态存储，`definitions` 是你定义的工作流清单。

## 注意事项

- 每次调用 `Ai::provider()` 都创建独立实例。需要连续配置提示词、工具和发送请求时，请保存该实例。
- Agent 实例带有单次执行状态，每次 `Ai::agent()` 都会新建，**不要缓存 Agent 实例**。
- Workflow 实例同理，每次 `Ai::workflow()` 新建；同一个 `runId` 才代表同一次运行。
- 工作流节点之间靠事件类型连接，同一个事件类只能对应一个节点，重复注册会在构图时直接报错。
- 人工审批依赖 `workflow.persistence` 与 `ai.memory` 都指向共享后端；两者都用 `memory` 时只能在同一个进程内完成审批。
- 流式请求每个都使用独立连接，请求结束后由框架客户端关闭，不与其他请求共享。
- 超时通过 `http.timeout` 配置，同时作用于连接读取与整体请求。
