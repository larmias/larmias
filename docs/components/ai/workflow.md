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
| `start(array $input = [])` | 播种初始状态并启动新运行 |
| `retry()` | 重试失败的运行，复用已完成的节点记录 |
| `resume(?array $payload = null)` | 继续暂停中的运行，可携带外部输入 |
| `pending()` | 当前等待中的中断请求，无暂停时返回 `null` |
| `isSuspended()` | 是否有待处理的中断 |

运行标识的解析优先级：**显式传入 > `definitions.{别名}.run` 指定的 Context 字段 > 随机生成**。同一个 `runId` 才代表同一次运行。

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

## 配置

```php
'workflow' => [
    'persistence' => 'cache',     // 引擎运行状态存储

    'definitions' => [
        'report' => [
            'class' => \App\Ai\ReportWorkflow::class,
            'persistence' => 'cache',   // 默认取 ai.workflow.persistence
            'run' => 'report_id',       // 从 Context 取运行标识的字段名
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
