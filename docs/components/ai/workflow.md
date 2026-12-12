# Workflow

Agent 是一张固定形状的图（推理 → 工具 → 再推理），路径由模型决定。Workflow 把形状交给你：节点顺序写在代码里，适合需要固定流程、分阶段产出或跨天恢复的场景。

## 核心约定：一个事件对应一个节点

neuron 的图**按事件类型路由**——节点 `__invoke()` 的第一个参数类型就是它处理的事件。阶段之间要靠事件类衔接：

```php
use NeuronAI\Workflow\Events\Event;

final class Researched implements Event
{
    public function __construct(public readonly string $brief) {}
}
```

上游节点把结果放进事件返回，下游节点声明接收它，图就自动连起来了。同一个事件类只能对应一个节点，重复注册会在构图时报错。

## 定义工作流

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

`AgentNode` 构造参数为 `agent`（配置别名或类名）、`instruction`（追加指令，可选）、`thread`（会话标识，可选）。它做四件事：按名字取 Agent → 派生会话标识 → 把上游事件转成提问 → 把结果写进状态。

- 会话标识固定为 `"{运行标识}:{节点键}"`，节点键默认是类名去掉 `Node` 后的小写形式，可用子类属性 `$outputKey` 覆盖。同一节点重复执行能续上历史，也不会和别的节点串话。
- 上游事件的公开属性会被序列化成 JSON 作为提问；想让事件自己决定内容，实现 `Workflow\Contracts\WorkflowInput`。
- 结果写入 `agent_outputs.{节点键}`，同时更新 `last_output`。
- 节点内的 Agent 如果触发了工具审批会直接抛错——人工卡点应该放在工作流层，不要混用。

需要在节点内输出增量时，用 `streamAgent()`：

```php
use Generator;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\WorkflowState;

final class ResearchNode extends AgentNode
{
    public function __invoke(StartEvent $event, WorkflowState $state): Generator
    {
        $output = yield from $this->streamAgent($event, $state);

        return new Researched($output);
    }
}
```

`streamAgent()` 把 Agent 的分片原样交给上层（`streamSse()` 会编码成 `delta`、`tool` 等事件），完成后同样写入 `agent_outputs` 与 `last_output`。

## 运行与恢复

```php
use Larmias\Ai\Facade\Ai;

$workflow = Ai::workflow(ReportWorkflow::class, runId: 'report:42');

$state = $workflow->start(['topic' => '协程调度']);

echo $state->get('agent_outputs')['researcher'];
echo $state->get('last_output');

// 失败后重试：已完成的节点不会重跑
$state = Ai::workflow(ReportWorkflow::class, 'report:42')->retry();

// 暂停中的人工卡点
$workflow = Ai::workflow(ReportWorkflow::class, 'report:42');
if ($workflow->isSuspended()) {
    $request = $workflow->pending();          // ?InterruptRequest
    $state = $workflow->resume(['approved' => true]);
}
```

`Workflow` 提供的方法：

| 方法 | 说明 |
| --- | --- |
| `start(array $input = [], ?string $tag = null)` | 播种初始状态并启动新运行，`tag` 写入运行快照 |
| `startStream(array $input = [], ?string $tag = null)` | 播种初始状态并返回原始事件流 |
| `startStreamSse(array $input = [], ?string $tag = null)` | 播种初始状态并返回 SSE 帧流 |
| `stream(?ExecutionRequest $request = null)` | 对一次请求返回原始事件流 |
| `streamSse(?ExecutionRequest $request = null)` | 对一次请求返回 SSE 帧流 |
| `retry()` | 重试失败的运行，复用已完成的节点记录 |
| `resume(?array $payload = null)` | 继续暂停中的运行，可携带外部输入 |
| `pending()` | 当前等待中的中断请求，无暂停时返回 `null` |
| `isSuspended()` | 是否有待处理的中断 |

运行标识的解析优先级：**显式传入 > `definitions.{别名}.run` 指定的 Context 字段 > 随机生成**。同一个 `runId` 才代表同一次运行。

## 流式输出

`stream()` 产出节点内流出的原始对象，`streamSse()` 直接把同一批对象编码成 SSE 帧：

```php
$workflow = Ai::workflow('report', 'report:42');

foreach ($workflow->startStreamSse(['topic' => '协程调度']) as $frame) {
    echo $frame;
}
```

需要自行控制请求时，可以传入 `ExecutionRequest`，例如续跑暂停中的运行：

```php
use NeuronAI\Workflow\Executor\ExecutionRequest;

foreach ($workflow->streamSse(ExecutionRequest::resume(['approved' => true])) as $frame) {
    echo $frame;
}
```

Facade 提供 `Ai::workflowStream('report', $input, 'report:42')` 作为等价快捷方式。

SSE 帧约定：

| 事件 | 数据 |
| --- | --- |
| `delta` / `reasoning` / `tool` / `image` / `audio` | 节点内流出的 Agent 分片 |
| `interrupt` | 当前等待中的中断请求 |
| `error` | 运行失败信息 |
| `done` | `workflow_id`、`run_id`、`status` |

`streamSse()` 会把运行异常转成 `error` 事件后结束，不再抛出；需要自行处理异常时使用 `stream()` 或 `events()`。

节点只产出它主动 `yield` 的对象。普通 `AgentNode` 使用非流式 `chat()`，不会产生增量；需要增量时用 `streamAgent()`（见上文 AgentNode 一节）。

## 运行参数

`definitions.{别名}` 支持以下运行参数：

| 配置 | 说明 |
| --- | --- |
| `max_steps` | 单次运行最大节点步数，超出直接失败，防止路由循环失控 |
| `lease_timeout` | 运行租约秒数；进程被杀后要等租约过期才允许新的执行接管，`null` 表示不启用 |
| `retain_completion` | 完成后保留结果，供 `status()` 读取，直到显式 `acknowledge()` |
| `tag` | 写入运行快照的标签，也可以在 `start($input, $tag)` 时临时覆盖 |
| `middleware` | 全局中间件类名列表 |
| `node_middleware` | `节点类名 => 中间件类名列表`，只作用于指定节点 |

中间件实现 `NeuronAI\Workflow\Middleware\WorkflowMiddleware`，每次装配都会从容器新建实例。

## 节点级重试

节点通过 `RetryableNode` 接入重试。trait 重写 `run()`，异常时重新执行整个节点（包含流式过程）；`RetryMiddleware` 只负责把配置策略注入当前执行片段。

```php
use Larmias\Ai\Workflow\Nodes\Concerns\RetryableNode;

final class ResearchNode extends AgentNode
{
    use RetryableNode;

    public function __construct(string $agent, ?string $instruction = null, ?string $thread = null)
    {
        parent::__construct($agent, $instruction, $thread);

        $this->retry(3, 200);   // 也可以只靠配置
    }
}
```

配置方式：在 `definitions.{别名}.node_middleware` 注册 `RetryMiddleware`，策略从 `workflow.retry` 与 `workflow.node_retry.{节点类}` 读取：

```php
'workflow' => [
    'retry' => [
        'attempts' => 3,     // 总尝试次数，1 表示不重试
        'delay' => 200,      // 两次尝试之间的等待毫秒数
    ],

    'node_retry' => [
        \App\Ai\ResearchNode::class => ['attempts' => 5, 'delay' => 500],
    ],

    'definitions' => [
        'report' => [
            'class' => \App\Ai\ReportWorkflow::class,
            'node_middleware' => [
                \App\Ai\ResearchNode::class => [\Larmias\Ai\Workflow\Middleware\RetryMiddleware::class],
            ],
        ],
    ],
],
```

规则与限制：

- 只有使用 `RetryableNode` 的节点会重试；普通节点注册 `RetryMiddleware` 不会产生重试。
- 工作流控制流异常（暂停/中断）、`WorkflowException` 与 `AiException` 不重试。
- `retryWhen()` 可以进一步限制异常范围，参数为异常与当前尝试次数。
- 重试会重新执行整个节点；节点内 `memoize()` 已提交的记录会跨尝试复用，有外部副作用的节点必须保证幂等。
- 流式节点重试时，失败前已经发出的分片会再次发送。
- `retry()` 的等待是进程内 `usleep`，长退避不要放在常驻 worker 里。

## 生命周期管理

不需要自己拼装实例，可以直接通过 Facade 查询和推进运行：

```php
use Larmias\Ai\Facade\Ai;

$snapshot = Ai::workflowStatus('report', 'report:42');

if ($snapshot?->interrupt !== null) {
    $state = Ai::resumeWorkflow('report', ['approved' => true], 'report:42');
}

Ai::abandonWorkflow('report', 'report:42');       // 丢弃暂停或失败的运行
Ai::acknowledgeWorkflow('report', 'report:42');   // 释放 retain_completion 保留的结果
```

对应管理器接口 `WorkflowManagerInterface` 的 `status()`、`resume()`、`abandon()`、`acknowledge()`。`acknowledge()` 在没有运行或结果已释放时不做处理。

## 分支与纯逻辑节点

节点的返回类型可以是事件联合类型，运行时按条件返回不同事件，图会走到不同下游。`ClosureNode` 是把闭包挂到节点上的薄壳，规则判断不消耗模型调用：

```php
use Larmias\Ai\Workflow\Nodes\ClosureNode;
use NeuronAI\Workflow\WorkflowState;

$guard = new class(
    fn(Researched $event, WorkflowState $state) => $state->get('amount') > 100
        ? new Approved($event->brief)
        : new Rejected($event->brief)
) extends ClosureNode {
    public function __invoke(Researched $event, WorkflowState $state): Approved|Rejected
    {
        return $this->apply($event, $state);
    }
};
```

## 并行分支

`ParallelNode` 负责 fork，`JoinNode` 负责汇合。分支之间靠事件类型连接，每个分支必须有独立的事件和节点：

```php
use Larmias\Ai\Workflow\Nodes\JoinNode;
use Larmias\Ai\Workflow\Nodes\ParallelNode;
use NeuronAI\Workflow\Events\ParallelEvent;

final class ResearchFork extends ParallelEvent {}

final class FanOutNode extends ParallelNode
{
    public function __invoke(StartEvent $event, WorkflowState $state): ResearchFork
    {
        return $this->fork(ResearchFork::class, [
            'docs'   => new SearchDocs((string) $state->get('topic')),
            'issues' => new SearchIssues((string) $state->get('topic')),
        ]);
    }
}

final class FanInNode extends JoinNode
{
    public function __invoke(ResearchFork $event, WorkflowState $state): StopEvent
    {
        return new StopEvent($this->join($event, $state));
    }
}
```

- `fork()` 接收 `ParallelEvent` 子类与 `分支名 => 起始事件`
- `forkEach()` 从列表批量生成分支，回调返回 `[分支名, 事件]`
- `JoinNode::join()` 把全部结果写入状态 `branches`，`branchResult()` / `branchResults()` 只读
- 每个分支必须以 `StopEvent` 结束，`StopEvent` 的构造参数就是该分支结果
- 并发执行共享同一批节点实例，两个分支不能复用同一个节点

分支执行器通过 `definitions.{别名}.branch_runner` 选择：

```php
'branch_runner' => 'auto',        // 默认：有协程能力就并发，否则顺序
// 'branch_runner' => 'engine',   // 强制引擎协程并发，不支持时装配失败
// 'branch_runner' => 'coroutine',// engine 的别名
// 'branch_runner' => 'sequential', // 始终顺序执行
// 'branch_runner' => 'async',    // neuron 的 Amp 实现，需要 amphp/amp
// 'branch_runner' => \App\Ai\MyBranchRunner::class,
```

`auto` 使用框架的 `EngineBranchRunner`：有 `CoroutineInterface` 与 `ChannelFactoryInterface` 时，每个分支在独立协程中执行，通过 Channel 把流式事件回传给主协程；CLI、单测或 `engine=none` 下自动回退为顺序执行。

并发执行要求持久化后端的提交过程不会让出协程：

- 并行分支共用同一个运行状态存储，vendor 用共享的控制快照做 CAS 期望值；带 I/O 的后端（`cache`、`redis`、`database` / `eloquent`、`file`）会让两个分支在「读控制记录 → 写回」之间交错，后提交者覆盖先提交者的控制记录，审批与等待中断会被静默丢弃
- 只有 `memory`（`InMemoryPersistence`）被视为并发安全，`auto` 遇到其他后端一律顺序执行
- `engine` / `coroutine` / `async` 搭配非内存后端会在装配阶段抛 `AiException`
- 自定义持久化需要实现 `Larmias\Ai\Workflow\Persistence\ConcurrentPersistenceInterface` 并返回 `true`，且必须保证提交不产生 I/O

其他并发限制：

- 每个分支必须使用独立的事件与节点，不能共用同一个节点实例
- 一个分支暂停后，其他分支不再启动新节点

`async` 依赖 neuron 的 `AsyncBranchRunner` 与 `amphp/amp`，未安装时会在装配阶段抛 `AiException`。自定义类必须实现 `NeuronAI\Workflow\Executor\BranchRunner`。

## 人工卡点、等待与定时

节点使用 `Interrupts` trait：

```php
use Larmias\Ai\Workflow\Nodes\Concerns\Interrupts;
use NeuronAI\Agent\Interrupt\Action;

final class ReviewNode extends Node
{
    use Interrupts;

    public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
    {
        $payload = $this->approve('确认继续？', [
            new Action('review', '审核'),
        ]);

        $state->set('decision', $payload['review'] ?? null);

        return new StopEvent();
    }
}
```

| 方法 | 说明 |
| --- | --- |
| `waitFor($event, $expiresAt = null)` | 等待外部事件，超时返回 `null` |
| `approve($message, $actions = [], $expiresAt = null)` | 等待人工审批，返回决策载荷 |
| `delay($seconds)` | 暂停指定秒数 |
| `delayUntil(DateTimeImmutable $wakeAt)` | 暂停到指定时间 |

工作流会进入 `suspended`，通过 `Ai::workflowStatus()` 读取 `InterruptRequest`，再用 `Ai::resumeWorkflow()` 提交输入。

`delay()` / `delayUntil()` / `waitFor(..., $expiresAt)` 在引擎 worker 内会自动挂到框架定时器：

- 到点后，`WorkflowTimer` 重新装配工作流并调用一次无输入的 `resume()`
- 多个 worker 同时恢复时，工作流租约/拒绝机制保证只有一个推进
- 进程重启、CLI 或 `engine=none` 下没有定时器，需要外部调度调用 `Ai::resumeWorkflow()`
- 可用 `workflow.timer.auto_resume = false` 关闭自动恢复
- 流式运行在流被完整消费后才会安排下一次恢复

## 配置

```php
'workflow' => [
    'persistence' => 'cache',     // 引擎运行状态存储

    'retry' => [                  // 节点级重试默认策略
        'attempts' => 3,
        'delay' => 200,           // 毫秒
    ],

    'node_retry' => [             // 按节点类覆盖
        // \App\Ai\ResearchNode::class => ['attempts' => 5, 'delay' => 500],
    ],

    'timer' => [                  // 定时暂停的进程内自动恢复
        'auto_resume' => true,
    ],

    'definitions' => [
        'report' => [
            'class' => \App\Ai\ReportWorkflow::class,
            'persistence' => 'cache',      // 默认取 ai.workflow.persistence
            'run' => 'report_id',          // 从 Context 取运行标识的字段名
            'max_steps' => 20,             // 单次运行最大节点步数
            'lease_timeout' => 600,        // 运行租约秒数
            'retain_completion' => false,  // 完成后保留结果直到 acknowledge
            'tag' => 'report',             // 运行标签
            // auto 并发要求持久化支持并发提交；file 会自动降级为顺序
            'branch_runner' => 'auto',     // auto|engine|coroutine|sequential|async，或 BranchRunner 类名
            'middleware' => [],            // 全局中间件类名
            'node_middleware' => [],       // 节点类名 => 中间件类名列表
        ],
    ],

    'stores' => [
        'memory' => ['driver' => \NeuronAI\Workflow\Persistence\InMemoryPersistence::class],
        'cache' => [
            'driver' => \Larmias\Ai\Agent\Persistence\CachePersistence::class,
            'store' => env('AI_MEMORY_STORE'),
            'prefix' => 'ai:flow:',
            'ttl' => (int) env('AI_WORKFLOW_TTL', '604800'),
        ],
        'file' => [
            'driver' => \NeuronAI\Workflow\Persistence\FilePersistence::class,
            'directory' => null,        // 为空时使用运行时目录下的 ai/flow
            // 文件后端不是 CAS 协议，不支持并行分支同时提交；auto 会降级为顺序执行
        ],
    ],
],
```

`persistence` 与 `definitions` 都在 `ai.workflow` 下：单数的 `persistence` 是默认运行状态存储，`definitions` 是你定义的工作流清单。

## 注意事项

- Workflow 实例持有单次执行状态，每次 `Ai::workflow()` 新建，不要缓存复用。
- 工作流节点之间靠事件类型连接，同一个事件类只能对应一个节点。
- 需要跨请求恢复时，`workflow.persistence` 指向共享后端；与 Agent 人工审批配合时，`ai.memory` 也必须是共享后端，详见 [Agent 的人工审批](/components/ai/agent#人工审批)。
- 未配置的别名或不存在的类会抛出 `Larmias\Ai\Exceptions\AiException`。
