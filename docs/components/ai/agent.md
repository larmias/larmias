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
        'instructions' => null,         // 非空时覆盖类里的提示词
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
| `instructions` | 覆盖类中 `instructions()` 的提示词 |
| `persistence` | 运行状态存储，人工审批跨请求恢复时必须是共享后端 |
| `skills` | 要挂载的技能别名列表 |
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

三种后端怎么选：

| 后端 | 适用场景 | 并发安全 | 注意 |
| --- | --- | --- | --- |
| `memory` | 单元测试、单次请求内的临时对话 | — | 进程内有效，切 worker 即丢 |
| `cache` | 生产默认，Redis 时天然跨机 | 依赖原子比较并交换 | File、Memory 和 Redis 驱动支持 |
| `database` | 需要审计、按线程查询、长期留存 | 唯一键 + 自增主键 | 需先建表 |

缓存驱动按线程比较并交换消息索引，消息 ID 用于去重，每条消息保留独立到期时间。自定义缓存驱动需实现 `AtomicStringStoreInterface`。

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

## 事件

容器中存在 `Psr\EventDispatcher\EventDispatcherInterface` 时，Agent 会被自动挂上事件分发器，neuron 的工具调用与推理事件都能被框架监听器接收：

```php
$dispatcher->on(\NeuronAI\Agent\Observability\ToolCalled::class, function ($event) {
    // 记录工具调用耗时与参数
});
```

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

## 注意事项

- 每次调用 `Ai::agent()` 都会新建实例，不要缓存 Agent。
- Agent 节点里触发工具审批不能直接用于 Workflow；人工卡点请放在工作流层，见 [Workflow](/components/ai/workflow)。
- 缺少提供者配置、未知存储驱动、不可恢复的审批都会抛出 `Larmias\Ai\Exceptions\AiException`。
