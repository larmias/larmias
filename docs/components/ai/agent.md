# Agent

Agent 在模型提供者之上接管了工具调用循环与会话记忆，框架负责提供者、工具、存储和线程的装配。装配入口是 `Ai::agent()`，由 `AgentManager` 每次创建新实例。

## 定义一个 Agent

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

子类只需声明提示词与工具，提供者、会话存储、线程与事件分发由 `AgentManager` 注入。RAG Agent 请继承 `Larmias\Ai\Agent\RAG\RagAgent`，见 [RAG](/components/ai/rag)。

## 调用

```php
use Larmias\Ai\Facade\Ai;
use NeuronAI\Chat\Messages\UserMessage;

$agent = Ai::agent(SupportAgent::class, threadId: 'user:42');

$state = $agent->chat(new UserMessage('我的订单到哪了？'));

echo $state->getMessage()?->getContent();
```

`Ai::agent()` 的第一个参数可以是类名，也可以是 `config/ai.php` 中 `agents` 的别名。也可以直接传字符串：

```php
$message = Ai::agent('support', 'user:42')->chat('你好')->getMessage();
```

> Agent 持有单次执行状态，每次 `Ai::agent()` 都会新建，不要缓存复用。

## 配置

```php
'agents' => [
    'support' => [
        'class' => \App\Ai\SupportAgent::class,
        'provider' => 'deepseek',       // 默认取 ai.default
        'memory' => 'cache',            // 默认取 ai.memory.default
        'thread' => 'user_id',          // 从 Context 读取线程标识的字段
        'context_window' => 32000,
        'history_trim_ratio' => 0.7,
        'tool_max_runs' => 10,
        'max_steps' => 20,              // 单次运行最大节点步数
        'lease_timeout' => 600,         // 运行租约秒数
        'instructions' => null,         // 非空时覆盖类里的提示词
        'output_class' => null,         // 结构化输出的默认 DTO 类名
        'instructions_cache' => false,  // 系统提示词启用提供者缓存
        'middleware' => [],             // 全局中间件类名列表
        'summarize' => [                // 长会话自动摘要
            'max_tokens' => 50000,
            'messages_to_keep' => 5,
        ],
        'tool_search' => [              // 工具按需加载
            'top_n' => 5,
            'pool' => [\App\Ai\Tools\ReportTool::class],
        ],
        'persistence' => 'cache',       // 运行状态存储，用于恢复审批
        'skills' => ['report'],         // 挂载的技能别名
    ],
],
```

| 配置项 | 说明 |
| --- | --- |
| `class` | Agent 类名，必须是 `Agent` 或 `RagAgent` 的子类 |
| `provider` | 提供者别名，留空使用 `ai.default` |
| `memory` | 会话存储别名，留空使用 `ai.memory.default` |
| `thread` | 从 Context 中取线程 ID 的字段名 |
| `context_window` | 上下文窗口大小 |
| `history_trim_ratio` | 历史裁剪比例 |
| `tool_max_runs` | 单次会话工具调用上限 |
| `max_steps` | 单次运行最大节点步数，防止路由循环失控 |
| `lease_timeout` | 运行租约秒数，进程被强杀后多久允许恢复 |
| `instructions` | 覆盖类中 `instructions()` 的提示词 |
| `output_class` | 结构化输出的默认 DTO 类名，`Ai::structured()` 未显式传类名时使用 |
| `instructions_cache` | 为 `true` 时把系统提示词标记为提供者缓存，适合长提示词 |
| `persistence` | 运行状态存储，人工审批跨请求恢复时必须是共享后端 |
| `skills` | 要挂载的技能别名列表 |
| `middleware` | 全局中间件类名列表，需实现 `WorkflowMiddleware` |
| `summarize` | 长会话摘要参数：`max_tokens`、`messages_to_keep`、可选 `prompt` |
| `tool_search` | 工具按需加载：`top_n` 与 `pool` 工具类名列表 |
| `store` / `embeddings` | RAG 专用，引用 `ai.rag.stores` / `ai.rag.embeddings.providers` |

## 工具

工具继承 `Larmias\Ai\Agent\Tools\Tool`，可以直接从容器取服务与配置：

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

`Tool` 基类额外提供 `container()` 与 `config()` 两个辅助方法。`tools()` 里可以直接返回工具类名、工具实例或 neuron 的 `Toolkit`；类名会由 `ToolResolver` 通过容器解析，因此构造注入可用。

工具抛出的异常会被 neuron 转成工具结果回填给模型，不会中断整次请求；单个工具的单次会话调用上限由 `tool_max_runs` 控制。

### 结果截断

工具输出过长会把上下文打满，可以全局限制：

```php
'tools' => [
    'result_max_chars' => 8000,   // 0 表示不限制
],
```

超长文本会截断并在末尾标注被裁掉的字符数；`ToolOutput` 形式的多模态结果不截断。技能与 MCP 工具包同样生效。

## 技能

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
- 技能只是工具包，不携带额外文档；需要长文参考资料时请用 RAG。

## 长会话压缩与工具按需加载

运行期治理全部通过配置挂载：

```php
'agents' => [
    'support' => [
        'class' => \App\Ai\SupportAgent::class,
        'middleware' => [\App\Ai\Middleware\AuditMiddleware::class],
        'summarize' => [
            'max_tokens' => 50000,      // 历史超过该 token 数时触发摘要
            'messages_to_keep' => 5,    // 摘要后保留最近多少条消息
            'prompt' => null,           // 可选，覆盖默认摘要提示词
        ],
        'tool_search' => [
            'top_n' => 5,
            'pool' => [\App\Ai\Tools\ReportTool::class, \App\Ai\Skills\ReportToolkit::class],
        ],
    ],
],
```

- `middleware`：自定义全局中间件，每个类由容器解析，需实现 `NeuronAI\Workflow\Middleware\WorkflowMiddleware`，每次装配新建实例。
- `summarize`：历史超过 `max_tokens` 时调用模型生成摘要并替换旧消息，摘要复用 Agent 自身的提供者；`max_tokens` 设为 0 可关闭。
- `tool_search`：`pool` 里的工具不再全量注册，模型通过 `tool_search` 按需检索；`Toolkit` 会被展平为内部工具。

注意：

- `pool` 里的工具不要再写进 `tools()`，否则会重新全量注册，装配时直接抛 `AiException`。
- 摘要会重写历史并清空已归档消息，需要审计时不要开启；账单请用 `Ai::usage()`，摘要前的消息无法还原。
- `tool_search` 让工具可用性变得不确定，工具的使用规范请写进 `instructions`。

## 会话与线程

线程标识的解析优先级：**显式传入 > `agents.{别名}.thread` 指定的 Context 字段 > Context 中的 `ai.thread_id` > 随机生成**。

```php
$agent = Ai::agent('support', 'user:42');          // 显式指定
$agent = Ai::agent('support');                     // 按配置从 Context 解析
```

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
            'ttl' => 604800,        // 会话空闲过期时间（秒）；已归档的消息在写入 ttl 秒后清理
        ],
        'database' => [
            'driver' => \Larmias\Ai\Agent\Memory\DatabaseMessageStore::class,
            'connection' => null,   // 空则使用默认数据库连接
            'table' => 'ai_chat_messages',
        ],
    ],
],
```

三种后端怎么选：

| 后端 | 适用场景 | 并发安全 | 注意 |
| --- | --- | --- | --- |
| `memory` | 单元测试、单次请求内的临时对话 | — | 进程内有效，切 worker 即丢 |
| `cache` | 生产默认，Redis 时天然跨机 | 依赖原子比较并交换 | File、Memory 和 Redis 驱动支持 |
| `database` | 需要审计、按线程查询、长期留存 | 唯一键 + 自增主键 | 需先建表 |

缓存驱动按线程比较并交换消息索引，消息 ID 用于去重，每条消息保留独立到期时间。自定义缓存驱动需实现 `AtomicStringStoreInterface`。会话索引的单键 CAS 写入默认最多重试 32 次并带短随机退避，超过后抛 `AiException`。

`database` 后端把消息顺序交给表主键，`(thread_id, message_id)` 唯一键保证追加幂等。建表语句随包提供（`publish/sql/ai_chat_messages.mysql.sql` 与 `ai_chat_messages.sqlite.sql`）：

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

`payload` 存 `Message::jsonSerialize()` 的 JSON，结构由 neuron 维护。数据库后端不设 TTL，留存策略由业务侧清理任务决定。

## 历史、清空与用量

读取历史按消息 ID 向前翻页，`limit` 表示取该位置之前最近的条数：

```php
use Larmias\Ai\Facade\Ai;

// 最近 20 条
$messages = Ai::history('support', 'user:42', 20);

foreach ($messages as $message) {
    echo $message->getRole(), ': ', $message->getContent(), PHP_EOL;
}

// 继续向前翻页：把当前页第一条的 ID 作为 $before
$older = Ai::history('support', 'user:42', 20, $messages[0]->getId());
```

`Ai::clear()` 会删除该线程的全部消息，同时放弃持久化里仍在等待审批的运行，适合“新会话”按钮：

```php
Ai::clear('support', 'user:42');
```

`Ai::usage()` 汇总线程累计用量，已归档的消息也计入，可以直接用于计费或额度展示：

```php
$usage = Ai::usage('support', 'user:42');
// ['input' => 1200, 'output' => 340, 'cached' => 0, 'reasoning' => 0, 'total' => 1540, 'messages' => 8]
```

读历史与用量不会装配 Agent，只按 `agents.{别名}.memory` 取会话存储，因此不会创建提供者实例。数据库存储实现了用量聚合接口，直接以 SQL 聚合已写入消息的 token 用量（不支持 JSON 提取时回退分块累加），不会加载整段消息对象。

### 会话列表

缓存后端默认不维护会话列表，需要在 `ai.memory.stores.cache.index` 打开；数据库后端直接从消息表聚合，无需配置：

```php
'memory' => [
    'stores' => [
        'cache' => [
            // ...
            'index' => [
                'enabled' => true,
                'max' => 200,          // 最多保留多少个会话
                'title_length' => 40,  // 标题截断长度
                'max_retries' => 32,   // 单键 CAS 冲突时的最大重试次数
            ],
        ],
    ],
],
```

```php
$threads = Ai::threads('support', 20);
// [['id' => 'user:42', 'title' => '我的订单到哪了', 'updated_at' => 1765000000], ...]

// 删除消息并移除索引
Ai::forgetThread('support', 'user:42');
```

标题取该线程第一条用户消息，后续运行只更新活跃时间。`memory` 后端不提供列表，`Ai::threads()` 返回空数组；数据库后端的 `title` 为空字符串，需要标题时按线程查历史自行生成。

会话按 Agent 隔离：同一个线程标识在不同 Agent 下互不可见，`Ai::threads('support')` 不会列出其他 Agent 的会话，`Ai::forgetThread()` 也不会影响其他 Agent。数据库后端靠消息表的 `agent` 列隔离，升级时需要按 `src/ai/publish/sql/` 的建表语句补列并回填。

## 结构化输出

DTO 用 `SchemaProperty` 描述字段，neuron 会据此生成 JSON Schema 并校验模型输出：

```php
namespace App\Ai\Dtos;

use NeuronAI\StructuredOutput\SchemaProperty;

final class Ticket
{
    #[SchemaProperty(title: '标题', description: '工单标题', required: true)]
    public string $title = '';

    #[SchemaProperty(title: '优先级', description: '1 到 5', required: true, min: 1, max: 5)]
    public int $priority = 3;
}
```

在配置里指定默认 DTO 后直接调用：

```php
'agents' => [
    'support' => [
        'class' => \App\Ai\SupportAgent::class,
        'output_class' => \App\Ai\Dtos\Ticket::class,
    ],
],
```

```php
use Larmias\Ai\Facade\Ai;

$ticket = Ai::structured('support', '帮我建一个登录失败的工单', threadId: 'user:42');

echo $ticket->title, ' / ', $ticket->priority;
```

也可以显式传类名覆盖配置，第三个参数是校验失败时的重试次数：

```php
$ticket = Ai::structured('support', $question, \App\Ai\Dtos\Ticket::class, 2, 'user:42');
```

空值与异常边界：

- 未配置 `output_class` 且调用时未传类名会抛 `AiException`。
- 模型输出不是合法 JSON 或校验不通过时，按 `maxRetries` 重试，仍失败抛 `AgentException`；无法反序列化为 DTO 时抛 `NeuronAI\StructuredOutput\Deserializer\DeserializerException`。
- 若运行因工具审批暂停，返回值为 `null`，应改用 `Ai::pending()` 判断，而不是当成反序列化失败。

## 流式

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

### 接入 SSE

`StreamTranslator` 把 neuron 分片翻译成前端可读的事件，`meta` / `done` / `error` 由调用方补：

```php
use Larmias\Ai\Agent\Streaming\StreamTranslator;
use Larmias\HttpServer\Handler\SseHandler;
use NeuronAI\Chat\Messages\UserMessage;
use Throwable;

$agent = Ai::agent('support', 'user:42');

$handler->send([
    'event' => 'meta',
    'data' => (string) json_encode(['thread' => $agent->getThreadId()], JSON_UNESCAPED_UNICODE),
]);

try {
    $generator = $agent->stream(new UserMessage($question));

    foreach ($generator as $chunk) {
        $event = StreamTranslator::translate($chunk);

        if ($event === null) {
            continue;
        }

        $handler->send([
            'event' => $event['event'],
            'data' => (string) json_encode($event['data'], JSON_UNESCAPED_UNICODE),
        ]);
    }

    $handler->send(['event' => 'done', 'data' => '{}']);
} catch (Throwable $e) {
    $handler->send([
        'event' => 'error',
        'data' => (string) json_encode(['message' => $e->getMessage()], JSON_UNESCAPED_UNICODE),
    ]);
} finally {
    $handler->end();
}
```

| 分片 | event | data |
| --- | --- | --- |
| `TextChunk` | `delta` | `text` |
| `ReasoningChunk` | `reasoning` | `text` |
| `ToolCallChunk` | `tool` | `phase=start`、`name`、`input` |
| `ToolArgumentChunk` | `tool` | `phase=args`、`name`、`delta`、`call_id` |
| `ToolResultChunk` | `tool` | `phase=done`、`name`、`result` |
| `ImageChunk` / `AudioChunk` | `image` / `audio` | `content` |

## 事件

容器中存在 `Psr\EventDispatcher\EventDispatcherInterface` 时，Agent 会被自动挂上事件分发器，neuron 的工具调用与推理事件都能被框架监听器接收：

```php
$dispatcher->on(\NeuronAI\Agent\Observability\ToolCalled::class, function ($event) {
    // 记录工具调用耗时与参数
});
```

每次运行结束还会派发 `Larmias\Ai\Agent\Events\AgentRunFinished`，携带线程、用量、耗时与中断状态：

```php
use Larmias\Ai\Agent\Events\AgentRunFinished;

$dispatcher->on(AgentRunFinished::class, function (AgentRunFinished $event) {
    // $event->agent、$event->threadId、$event->message
    // $event->usage: input / output / cached / reasoning / total / messages
    // $event->duration、$event->interrupted、$event->steps
});
```

`chat()`、`stream()`、`structured()` 都会派发；人工审批恢复通过 `Ai::approve()` / `Ai::decide()` 走管理器时也会补发，并在恢复后的那次运行里返回 `interrupted = false`。如果直接调用 `submitApprovalDecisions()->run()` 绕过管理器，则不会派发。

事件走 Agent 自身的 PSR 分发器，因此用 `Ai::agent()` 装配的实例需要容器里存在事件分发器；按量计费建议再配合 `Ai::usage()` 读取线程累计值。

需要直接落盘时，容器存在 `Psr\Log\LoggerInterface` 即会按 `ai.logging` 自动记录 neuron 事件与运行摘要，详见 [AI 组件](/components/ai#运行日志)。

## 人工审批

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

驳回的动作不会执行，模型收到的是拒绝说明，因此能继续给出替代方案。需要边审批边流式输出时，`AgentManagerInterface::decideStream()` 返回生成器：

```php
use Larmias\Ai\Agent\Contracts\AgentManagerInterface;

$manager = app()->get(AgentManagerInterface::class);

foreach ($manager->decideStream('support', 'user:42', [
    'call_abc' => 'approve',
]) as $chunk) {
    // 分片输出
}
```

**审批能跨请求恢复的前提是会话与运行状态都使用共享后端**：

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

`memory` 存储只存在于当前进程：会话用 `memory` 时调用 `pending()` / `approve()` 会直接抛 `AiException`，而不是在恢复时出现难懂的消息序列异常。运行状态默认保留七天，可通过 `ttl` 调整。

## 运行状态与中止

`Ai::status()` 返回当前运行快照，没有运行或已完成释放时返回 `null`；`Ai::abandon()` 丢弃运行：

```php
use NeuronAI\Workflow\WorkflowStatus;

$run = Ai::status('support', 'user:42');

if ($run?->status === WorkflowStatus::Suspended) {
    // 暂停中的运行：审批或外部工具结果未决
    echo $run->interrupt?->getMessage();
}

// 前端“停止生成”
Ai::abandon('support', 'user:42');
```

边界：

- 运行正在等待审批或外部工具结果时，`abandon()` 会抛 `AgentException`，必须先用 `approve()` / `reject()` / `submitToolResults()` 结清。
- 已完成的运行需要先 `acknowledge()` 释放，`abandon()` 会被拒绝。
- 跨请求读取或中止依赖共享的运行状态存储（`ai.workflow.persistence`），与审批要求一致。

## 外部工具结果

有些工具的执行属于前端或外部系统（打开页面、读取本地文件、人工填表）。这类工具继承 `NeuronAI\Tools\FrontendTool`，模型调用时运行会暂停并等待结果：

```php
use NeuronAI\Tools\FrontendTool;

class OpenPageTool extends FrontendTool
{
    public function __construct()
    {
        parent::__construct('open_page', '在浏览器中打开页面', [
            'type' => 'object',
            'properties' => ['url' => ['type' => 'string']],
            'required' => ['url'],
        ]);
    }
}
```

```php
$state = Ai::agent('support', 'user:42')->chat(new UserMessage('打开订单页'));

if ($state->isInterrupted()) {
    foreach (Ai::pendingToolResults('support', 'user:42') as $call) {
        // $call->getCallId()、$call->getName()、$call->getInputs()
    }
}

// 回填结果：调用 ID => ['result' => ...]，失败用 ['error' => '说明']
$state = Ai::submitToolResults('support', 'user:42', [
    'call_open' => ['result' => '已打开'],
]);
```

结果必须恰好包含 `result` 或 `error` 之一，`error` 必须是字符串。回填后模型收到工具结果继续推理；需要边回填边流式输出时用 `Ai::submitToolResultsStream()`。

## 注意事项

- 每次调用 `Ai::agent()` 都会新建实例，不要缓存 Agent。
- 机器人下载媒体资源默认单文件上限 `ai.bot.download.max_bytes`（20MB，0 表示不限制），并可通过 `ai.bot.download.allowed_hosts` 配置主机白名单（支持 `*.example.com`）；配置白名单时重定向会逐跳校验目标主机。
- Agent 节点里触发工具审批不能直接用于 Workflow；人工卡点请放在工作流层，见 [Workflow](/components/ai/workflow)。
- 缺少提供者配置、未知存储驱动、不可恢复的审批都会抛出 `Larmias\Ai\Exceptions\AiException`。
